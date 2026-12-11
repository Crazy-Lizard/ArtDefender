<?php

namespace App\Services\GraffitiModel;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Клиент локального сервиса дообученной модели (docker/graffiti-model).
 *
 * Сервис отдаёт PNG на белом фоне, дальше существующий конвейер
 * CutAiArtBackground вырезает фон через rembg, как и для API-модели.
 */
class FineTunedGraffitiClient
{
    public function enabled(): bool
    {
        return (bool) config('services.graffiti_model.enabled', true);
    }

    /**
     * Короткая проверка для формы создания. Намеренно не грузим модель:
     * health отвечает сразу, а веса поднимаются лениво при первом /generate.
     */
    public function status(): array
    {
        if (!$this->enabled()) {
            return [
                'available' => false,
                'demo'      => false,
                'detail'    => 'Дообученная модель отключена в конфигурации.',
            ];
        }

        $url = $this->baseUrl();

        if ($url === '') {
            return [
                'available' => false,
                'demo'      => false,
                'detail'    => 'Не задан адрес сервиса GRAFFITI_MODEL_URL.',
            ];
        }

        try {
            $response = Http::timeout(2)
                ->acceptJson()
                ->get($url . '/health');

            if ($response->failed()) {
                return [
                    'available' => false,
                    'demo'      => false,
                    'detail'    => 'Сервис ответил HTTP ' . $response->status() . '.',
                ];
            }

            $data = $response->json() ?: [];

            return [
                'available' => (bool) ($data['ready'] ?? false),
                'demo'      => (bool) ($data['demo'] ?? false),
                'loaded'    => (bool) ($data['loaded'] ?? false),
                'lora'      => (bool) ($data['lora_available'] ?? false),
                'model'     => $data['model'] ?? null,
                'detail'    => $data['detail'] ?? null,
            ];
        } catch (Throwable $e) {
            return [
                'available' => false,
                'demo'      => false,
                'detail'    => 'Сервис недоступен: ' . $e->getMessage(),
            ];
        }
    }

    /**
     * Отправляет запрос на генерацию. Ответ может быть как успешным PNG,
     * так и ошибкой — решение о повторе принимает job, а не клиент.
     */
    public function generate(string $prompt, string $style, int $seed): Response
    {
        $url = $this->baseUrl();

        if ($url === '') {
            throw new \RuntimeException('Не задан адрес GRAFFITI_MODEL_URL.');
        }

        $request = Http::timeout((int) config('services.graffiti_model.timeout', 840))
            ->acceptJson();

        if (filled(config('services.graffiti_model.token'))) {
            $request = $request->withHeaders([
                'X-Model-Token' => (string) config('services.graffiti_model.token'),
            ]);
        }

        return $request->post($url . '/generate', [
            'prompt' => $prompt,
            'style'  => $style,
            'seed'   => $seed,
            // 512 — родное разрешение SD 1.5. На CPU это заметно быстрее,
            // чем 768/1024, а итоговая картинка всё равно показывается
            // в карточке шириной 372 px.
            'width'  => (int) config('services.graffiti_model.width', 512),
            'height' => (int) config('services.graffiti_model.height', 512),
        ]);
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('services.graffiti_model.url', ''), '/');
    }
}
