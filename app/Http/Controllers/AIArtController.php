<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateAiArt;
use App\Models\AIArt;
use App\Models\Point;
use App\Services\GraffitiModel\FineTunedGraffitiClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class AIArtController extends Controller
{
    // Галерея опубликованных (публичная)
    public function index()
    {
        // [3] Здесь нет фильтра по request_status. Работа, которую модератор
        // отклонил для карты, всё равно останется в галерее, если is_published = true.
        // Если отклонение должно скрывать арт из всех публичных мест, добавьте
        // ->where('request_status', '!=', AIArt::REQUEST_REJECTED) или введите
        // отдельный флаг видимости для галереи.
        $aiArts = AIArt::published()->where('status', AIArt::STATUS_READY)
            ->with('user')->latest()->paginate(24);

        return view('ai-arts.index', ['aiArts' => $aiArts]);
    }

    // Форма-генератор
    public function create()
    {
        return view('ai-arts.create', [
            'backends' => $this->availableBackends(),
        ]);
    }

    /**
     * AJAX-статус моделей для селектора на форме. Проверка сервиса
     * не блокирует создание работы: даже если он лежит, пользователь
     * увидит предупреждение, а job сам повторит запрос.
     */
    public function modelsStatus(FineTunedGraffitiClient $client)
    {
        $fineTuned = $client->status();
        $options = AIArt::backendOptions();

        return response()->json([
            'models' => [
                [
                    'id'        => AIArt::BACKEND_API,
                    'label'     => $options[AIArt::BACKEND_API]['label'],
                    'available' => true,
                    'demo'      => false,
                    'detail'    => filled(config('services.pollinations.token'))
                        ? 'Платный тариф Pollinations.'
                        : 'Бесплатный лимит: 1 изображение / '
                            . (int) config('services.pollinations.free_cooldown', 46) . ' с.',
                ],
                [
                    'id'        => AIArt::BACKEND_FINE_TUNED,
                    'label'     => $options[AIArt::BACKEND_FINE_TUNED]['label'],
                    'available' => $client->enabled() && ($fineTuned['available'] ?? false),
                    'demo'      => (bool) ($fineTuned['demo'] ?? false),
                    'detail'    => $fineTuned['detail'] ?? null,
                ],
            ],
        ]);
    }

    // AJAX: создать черновик и запустить генерацию
    public function store(Request $request)
    {
        $validated = $request->validate([
            'prompt' => 'required|string|min:3|max:300',
            'style'  => 'required|in:stencil,wildstyle,throw-up,piece',
            'generation_backend' => ['nullable', Rule::in(array_keys($this->availableBackends()))],
        ]);

        $aiArt = AIArt::create([
            'user_id' => auth()->id(),
            'prompt'  => $validated['prompt'],
            'style'   => $validated['style'],
            'status'  => AIArt::STATUS_QUEUED,
            'generation_backend' => $validated['generation_backend'] ?? AIArt::BACKEND_API,
        ]);

        GenerateAiArt::dispatch($aiArt);

        return response()->json(['id' => $aiArt->id, 'status' => $aiArt->status]);
    }

    // AJAX: перегенерация черновика с новым промптом
    public function regenerate(Request $request, AIArt $aiArt)
    {
        abort_unless($aiArt->user_id === auth()->id(), 403);
        abort_unless(!$aiArt->is_published, 403, 'Опубликованную работу нельзя перегенерировать');

        $validated = $request->validate([
            'prompt' => 'required|string|min:3|max:300',
            'style'  => 'required|in:stencil,wildstyle,throw-up,piece',
            'generation_backend' => ['nullable', Rule::in(array_keys($this->availableBackends()))],
        ]);

        $aiArt->update([
            'prompt' => $validated['prompt'],
            'style'  => $validated['style'],
            'status' => AIArt::STATUS_QUEUED,
            'error'  => null,
            'generation_backend' => $validated['generation_backend'] ?? $aiArt->generation_backend,
        ]);

        GenerateAiArt::dispatch($aiArt);

        return response()->json(['id' => $aiArt->id, 'status' => AIArt::STATUS_QUEUED]);
    }

    // AJAX: поллинг статуса
    public function status(AIArt $aiArt)
    {
        abort_unless($aiArt->user_id === auth()->id(), 403);

        return response()->json([
            'status'    => $aiArt->status,
            'error'     => $aiArt->error,
            // ?v= — сбрасываем кэш браузера: при перегенерации файл перезаписывается под тем же именем
            'image_url' => $aiArt->image_url
                ? $aiArt->image_url . '?v=' . $aiArt->updated_at?->timestamp
                : null,
            'is_published' => $aiArt->is_published,
            'generation_backend' => $aiArt->generation_backend,
            'generation_backend_label' => $aiArt->generation_backend_label,
            'model' => $aiArt->model,
        ]);
    }

    // Страница работы (публичная для опубликованных, автору — и для черновиков)
    public function show(AIArt $aiArt)
    {
        $canView = $aiArt->is_published
            || (auth()->check() && (auth()->id() === $aiArt->user_id || auth()->user()->isModerator()));
        abort_unless($canView, 404);

        return view('ai-arts.show', ['aiArt' => $aiArt->load('user')]);
    }

    // Публикация: без координат (в галерею) или с ними (переход к размещению)
    public function publish(Request $request, AIArt $aiArt)
    {
        abort_unless($aiArt->user_id === auth()->id(), 403);
        abort_unless($aiArt->status === AIArt::STATUS_READY, 422, 'Картинка ещё не сгенерирована');

        // [4] Повторный publish для уже размещённой работы не сбрасывает
        // request_status в pending. Если автор снова откроет форму размещения
        // и поменяет точку, placeStore это сделает; но сама публикация
        // изменений не требует. Если нужно «любое изменение → на модерацию»,
        // лучше сбрасывать статус здесь или в отдельном update-методе.
        if (!$aiArt->is_published) {
            $aiArt->update(['is_published' => true, 'published_at' => now()]);
        }

        if ($request->boolean('with_coords')) {
            $target = route('ai-arts.place', $aiArt);
        } else {
            $target = route('ai-arts.index');
        }

        return $request->expectsJson()
            ? response()->json(['redirect' => $target])
            : redirect()->to($target);
    }

    // Карта с маркером для размещения
    public function place(AIArt $aiArt)
    {
        abort_unless($aiArt->user_id === auth()->id(), 403);
        abort_unless($aiArt->is_published, 403);

        return view('ai-arts.place', ['aiArt' => $aiArt]);
    }

    // Сохранение координат + отправка на модерацию
    public function placeStore(Request $request, AIArt $aiArt)
    {
        abort_unless($aiArt->user_id === auth()->id(), 403);
        abort_unless($aiArt->is_published, 403);

        $validated = $request->validate([
            'lat'     => 'required|numeric|between:-90,90',
            'lng'     => 'required|numeric|between:-180,180',
            'heading' => 'nullable|integer|between:0,359',
            'width_m' => 'nullable|numeric|between:0.5,20',
        ]);

        // 7 знаков — точность в ~1 см, совпадает с форматом points.lat/lng
        $lat = round($validated['lat'], 7);
        $lng = round($validated['lng'], 7);

        Point::firstOrCreate(['lat' => $lat, 'lng' => $lng]);

        $aiArt->update([
            'lat'     => $lat,
            'lng'     => $lng,
            'heading' => $validated['heading'] ?? null,
            'width_m' => $validated['width_m'] ?? $aiArt->width_m,
            'request_status' => AIArt::REQUEST_PENDING,
        ]);

        return $request->expectsJson()
            ? response()->json(['redirect' => route('ai-arts.show', $aiArt)])
            : redirect()->route('ai-arts.show', $aiArt)->with('success', 'Граффити размещено и отправлено на модерацию');
    }

    // AR-предпросмотр (для автора — даже черновика)
    public function ar(AIArt $aiArt)
    {
        abort_unless($aiArt->user_id === auth()->id() || $aiArt->is_published, 403);
        abort_unless($aiArt->status === AIArt::STATUS_READY, 404, 'Картинка ещё не сгенерирована');

        return view('ai-arts.ar', ['aiArt' => $aiArt]);
    }

    // iOS Quick Look: PNG -> USDZ через Python-сервис rembg
    public function model(AIArt $aiArt)
    {
        abort_unless($aiArt->status === AIArt::STATUS_READY, 404);
        abort_unless($aiArt->is_published || $aiArt->user_id === auth()->id(), 403);

        if (!$aiArt->image_path || !Storage::disk('public')->exists($aiArt->image_path)) {
            abort(404, 'Изображение не найдено');
        }

        $response = Http::timeout(60)
            ->attach('file', Storage::disk('public')->get($aiArt->image_path), 'graffiti.png')
            ->post(rtrim(config('services.rembg.url', 'http://rembg:8000'), '/') . '/usdz', [
                'width' => max(0.5, min(20, (float) ($aiArt->width_m ?: 3.0))),
            ]);

        abort_if($response->failed(), 502, 'USDZ service error');

        return response($response->body(), 200, [
            'Content-Type' => 'model/vnd.usdz+zip',
            'Content-Disposition' => 'inline; filename="graffiti-' . $aiArt->id . '.usdz"',
        ]);
    }

    /**
     * Список бэкендов, доступных для формы и валидации. Если сервис
     * выключен в конфиге, вариант fine_tuned не принимается даже вручную.
     */
    private function availableBackends(): array
    {
        $backends = AIArt::backendOptions();

        if (!config('services.graffiti_model.enabled', true)) {
            unset($backends[AIArt::BACKEND_FINE_TUNED]);
        }

        return $backends;
    }

    public function destroy(AIArt $aiArt)
    {
        if ($aiArt->user_id !== auth()->id() && !auth()->user()->isModerator()) {
            abort(403, 'Недостаточно прав');
        }

        collect([$aiArt->image_path, $aiArt->original_path])
            ->filter()->each(fn ($p) => Storage::disk('public')->delete($p));

        $aiArt->delete();

        return redirect()->route('map')->with('success', 'Удалено');
    }
}
