<?php

namespace App\Jobs;

use App\Models\AIArt;
use App\Services\GraffitiModel\FineTunedGraffitiClient;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class GenerateAiArt implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Значения по умолчанию — для API-пути. Дообученная модель переопределяет
     * их в конструкторе: у неё другая очередь и другие таймауты.
     */
    public $tries = 30;

    public $timeout = 240;

    private const SLOT_LOCK = 'ai-art:pollinations-slot-lock';
    private const NEXT_SLOT_AT = 'ai-art:pollinations-next-slot-at';

    public function __construct(public AIArt $aiArt)
    {
        // [26] Выбор очереди делаем в конструкторе: job сериализуется вместе
        // с public-свойством $queue, поэтому воркер подхватит нужную очередь.
        if ($aiArt->generation_backend === AIArt::BACKEND_FINE_TUNED) {
            $this->onQueue((string) config('services.graffiti_model.queue', 'graffiti'));

            // [31] Локальная SD 1.5 на CPU может рисовать несколько минут, а
            // первый запрос ещё и скачивает веса. Job-level timeout обязан быть
            // больше HTTP-таймаута клиента, иначе воркер убьёт job раньше, чем
            // Laravel успеет показать понятную ошибку. API-путь оставляем на
            // прежних 240 с, чтобы он не занимал воркер дольше нужного.
            $this->timeout = max(
                300,
                (int) config('services.graffiti_model.timeout', 840) + 60
            );

            // 60 попыток × ~30 с ожидания ≈ 30 минут на загрузку и генерацию.
            $this->tries = 60;
        }
    }

    public function handle(): void
    {
        $aiArt = $this->aiArt->fresh();   // берём свежую версию из БД, а не сериализованную

        if (!$aiArt || ($aiArt->status === AIArt::STATUS_READY && $aiArt->image_path)) {
            return;
        }

        if ($aiArt->generation_backend === AIArt::BACKEND_FINE_TUNED) {
            $this->generateWithFineTunedModel($aiArt);

            return;
        }

        $this->generateWithApi($aiArt);
    }

    private function generateWithApi(AIArt $aiArt): void
    {
        // Бесплатный Pollinations принимает 1 запрос раз в 45 секунд на IP.
        // Занимаем «слот» заранее; если он занят — отпускаем job на нужное время,
        // вместо того чтобы получать 402 и сразу падать.
        $waitSeconds = $this->reservePollinationsSlot();
        if ($waitSeconds > 0) {
            $aiArt->update(['status' => AIArt::STATUS_QUEUED, 'error' => null]);
            $this->release($waitSeconds);

            return;
        }

        $aiArt->update(['status' => AIArt::STATUS_GENERATING, 'error' => null]);

        // Просим модель рисовать на белой стене — фон потом легко вырезать
        $prompt = sprintf(
            'graffiti in %s style, "%s", spray paint on plain white wall, isolated artwork, front view',
            $aiArt->style,
            $aiArt->prompt
        );

        $seed = random_int(1, 999999);

        try {
            $resp = $this->requestImage($prompt, $seed);
        } catch (Throwable $e) {
            // Сетевые ошибки (timeout/DNS/connection reset) — тоже повод подождать
            // и попробовать снова, а не сразу помечать арт сломанным.
            $this->deferPollinationsSlot($this->cooldownSeconds());
            $aiArt->update(['status' => AIArt::STATUS_QUEUED, 'error' => null]);
            $this->release($this->cooldownSeconds());

            return;
        }

        // 402 Payment Required / 429 Too Many Requests / 5xx — это не
        // «сломалось навсегда», а «подожди и повтори». 402 от Pollinations means
        // free limit (1 image / 45s per IP), 503 — временная недоступность.
        if ($this->isRetryable($resp)) {
            $retryAfter = $this->retryAfterSeconds($resp);

            if ($resp->status() >= 500) {
                $retryAfter = max($retryAfter, $this->cooldownSeconds());
            }

            $this->deferPollinationsSlot($retryAfter);

            $aiArt->update(['status' => AIArt::STATUS_QUEUED, 'error' => null]);
            $this->release($retryAfter + 1);

            return;
        }

        if ($resp->failed()) {
            $aiArt->update([
                'status' => AIArt::STATUS_FAILED,
                'error'  => 'Image API error: HTTP ' . $resp->status(),
            ]);

            return;
        }

        // Сырой рендер кладём в отдельную подпапку хранилища
        $path = 'ai-arts/originals/' . $aiArt->id . '.png';
        Storage::disk('public')->put($path, $resp->body());

        $aiArt->update([
            'original_path' => $path,
            'seed'          => $seed,
            'model'         => $this->isPaidTier() ? 'pollinations-gen' : 'pollinations-classic',
            'status'        => AIArt::STATUS_CUTTING,
        ]);

        CutAiArtBackground::dispatch($aiArt);   // цепочка: запускаем следующий шаг
    }

    /**
     * [27] Промпт для дообученной модели собирает сам Python-сервис:
     * у LoRA есть свой trigger word, negative prompt и настройки LCM.
     * Laravel передаёт только пользовательский текст и стиль, чтобы при
     * замене весов не пришлось править PHP.
     */
    private function generateWithFineTunedModel(AIArt $aiArt): void
    {
        $aiArt->update(['status' => AIArt::STATUS_GENERATING, 'error' => null]);

        $seed = random_int(1, 999999);

        try {
            $resp = app(FineTunedGraffitiClient::class)
                ->generate($aiArt->prompt, $aiArt->style, $seed);
        } catch (Throwable $e) {
            $this->retryFineTuned($aiArt, 30, 'Сервис дообученной модели недоступен: ' . $e->getMessage());

            return;
        }

        if ($resp->failed()) {
            $status = $resp->status();

            // [29] 503 — модель ещё грузится, 429/502/504 — временные сбои.
            // 422 — нет весов LoRA, повторять бессмысленно: сразу показываем
            // понятную ошибку пользователю.
            if ($this->isFineTunedRetryable($status)) {
                $retryAfter = max(30, (int) ($resp->header('Retry-After') ?: 30));
                $this->retryFineTuned($aiArt, $retryAfter);

                return;
            }

            $detail = $resp->json('detail') ?: Str::limit(trim(strip_tags($resp->body())), 300);
            $aiArt->update([
                'status' => AIArt::STATUS_FAILED,
                'error'  => 'Fine-tuned model error: HTTP ' . $status
                    . ($detail ? ' — ' . $detail : ''),
            ]);

            return;
        }

        // [33] Не доверяем телу ответа blindly: сервис должен вернуть PNG,
        // а не HTML-страницу прокси или пустой ответ.
        $body = $resp->body();
        if ($body === '' || !str_starts_with($body, "\x89PNG\r\n\x1a\n")) {
            $aiArt->update([
                'status' => AIArt::STATUS_FAILED,
                'error'  => 'Дообученная модель вернула не PNG.',
            ]);

            return;
        }

        $path = 'ai-arts/originals/' . $aiArt->id . '.png';
        Storage::disk('public')->put($path, $body);

        $aiArt->update([
            'original_path' => $path,
            'seed'          => $seed,
            'model'         => $resp->header('X-Model')
                ?: (string) config('services.graffiti_model.name', 'graffiti-lora'),
            'status'        => AIArt::STATUS_CUTTING,
            // После временных 503 в error могло остаться сообщение о загрузке
            // модели. На успешной генерации его нужно очистить, иначе оно
            // «прилипнет» к готовой работе.
            'error'         => null,
        ]);

        CutAiArtBackground::dispatch($aiArt);
    }

    private function retryFineTuned(AIArt $aiArt, int $seconds, ?string $error = null): void
    {
        $aiArt->update([
            'status' => AIArt::STATUS_QUEUED,
            'error'  => $error,
        ]);

        $this->release(max(1, $seconds));
    }

    private function isFineTunedRetryable(int $status): bool
    {
        // 500 — это ошибка самой генерации (например, OOM), повторять её
        // бессмысленно. 503 — модель ещё грузится, 502/504 — сбой прокси.
        return in_array($status, [429, 502, 503, 504], true);
    }

    /**
     * Если job в итоге сгорит после всех повторов — не оставляем арт в вечном
     * «queued», а показываем пользователю понятную ошибку.
     */
    public function failed(?Throwable $e): void
    {
        $aiArt = $this->aiArt->fresh();

        if ($aiArt && $aiArt->status !== AIArt::STATUS_READY) {
            $backend = $aiArt->generation_backend === AIArt::BACKEND_FINE_TUNED
                ? 'дообученной модели'
                : 'API-модели';

            $aiArt->update([
                'status' => AIArt::STATUS_FAILED,
                'error'  => 'Не удалось получить изображение (' . $backend . '): '
                    . ($e?->getMessage() ?: 'исчерпаны повторы'),
            ]);
        }
    }

    private function requestImage(string $prompt, int $seed)
    {
        $paid = $this->isPaidTier();

        $baseUrl = $paid
            ? 'https://gen.pollinations.ai/image'
            : 'https://image.pollinations.ai/prompt';

        $params = [
            // Бесплатный classic API отдаёт максимум 768×768 и всегда с логотипом.
            'width'  => $paid ? 1024 : 768,
            'height' => $paid ? 1024 : 768,
            'seed'   => $seed,
        ];

        if ($paid) {
            $params['model'] = config('services.pollinations.model', 'black-forest-labs/flux.1-schnell');
        }

        $request = Http::timeout(180);

        if ($paid) {
            $request = $request->withToken(config('services.pollinations.token'));
        }

        return $request->get($baseUrl . '/' . urlencode($prompt), $params);
    }

    /**
     * Возвращает 0, если слот свободен и зарезервирован.
     * Иначе — сколько секунд нужно подождать.
     */
    private function reservePollinationsSlot(): int
    {
        // С API-ключом лимита «1 картинка / 45 сек» нет.
        if ($this->isPaidTier()) {
            return 0;
        }

        $lock = Cache::lock(self::SLOT_LOCK, 10);

        if (!$lock->get()) {
            return 3;
        }

        try {
            $nextAt = (int) Cache::get(self::NEXT_SLOT_AT, 0);
            $wait = $nextAt - now()->getTimestamp();

            if ($wait > 0) {
                return $wait;
            }

            Cache::put(
                self::NEXT_SLOT_AT,
                now()->addSeconds($this->cooldownSeconds())->getTimestamp(),
                3600
            );

            return 0;
        } finally {
            $lock->release();
        }
    }

    private function deferPollinationsSlot(int $seconds): void
    {
        Cache::put(
            self::NEXT_SLOT_AT,
            now()->addSeconds(max(1, $seconds))->getTimestamp(),
            3600
        );
    }

    private function isRetryable($response): bool
    {
        $status = $response->status();

        return in_array($status, [402, 429], true) || $status >= 500;
    }

    private function retryAfterSeconds($response): int
    {
        $header = $response->header('Retry-After');

        if (is_numeric($header)) {
            return max(1, (int) $header);
        }

        // На случай, если заголовка нет, но текст ошибки содержит "Retry after 20s".
        if (preg_match('/retry after\s+(\d+)\s*s/i', $response->body(), $matches)) {
            return max(1, (int) $matches[1]);
        }

        return $this->cooldownSeconds();
    }

    private function cooldownSeconds(): int
    {
        return max(1, (int) config('services.pollinations.free_cooldown', 46));
    }

    private function isPaidTier(): bool
    {
        return filled(config('services.pollinations.token'));
    }
}
