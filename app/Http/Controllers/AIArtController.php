<?php

namespace App\Http\Controllers;

use App\Jobs\GenerateAiArt;
use App\Models\AIArt;
use App\Models\Point;
use Illuminate\Http\Request;

class AIArtController extends Controller
{
    // GET /ai-arts — галерея всех сгенерированных
    public function index()
    {
        $aiArts = AIArt::with('user')->latest()->paginate(24);

        return view('ai-arts.index', ['aiArts' => $aiArts]);
    }

    // GET /ai-arts/create?lat=55.75&lng=37.61 — форма генерации.
    // Координаты приходят в query string, если пользователь кликнул по карте
    public function create(Request $request)
    {
        return view('ai-arts.create', [
            'lat' => $request->query('lat'),
            'lng' => $request->query('lng'),
        ]);
    }

    // POST /ai-arts — создаём запись и запускаем конвейер генерации
    public function store(Request $request)
    {
        $validated = $request->validate([
            'prompt'  => 'required|string|min:3|max:300',
            'style'   => 'required|in:stencil,wildstyle,throw-up,piece',
            'lat'     => 'nullable|numeric|between:-90,90',     // optional!
            'lng'     => 'nullable|numeric|between:-180,180',
            'heading' => 'nullable|integer|between:0,359',
            'width_m' => 'nullable|numeric|between:0.5,20',
        ]);

        // Если координаты передали сразу — точка обязана существовать в points (FK).
        // firstOrCreate идемпотентен: не создаст дубль на той же точке
        if (isset($validated['lat'], $validated['lng'])) {
            Point::firstOrCreate(['lat' => $validated['lat'], 'lng' => $validated['lng']]);
        }

        $aiArt = AIArt::create([
            'user_id' => auth()->id(),
            'prompt'  => $validated['prompt'],
            'style'   => $validated['style'],
            'lat'     => $validated['lat'] ?? null,
            'lng'     => $validated['lng'] ?? null,
            'heading' => $validated['heading'] ?? null,
            'width_m' => $validated['width_m'] ?? 3,
            'status'  => AIArt::STATUS_QUEUED,
        ]);

        // Запускаем конвейер: GenerateAiArt -> CutAiArtBackground
        GenerateAiArt::dispatch($aiArt);

        return redirect()->route('ai-arts.show', $aiArt)
            ->with('success', 'Нейросеть рисует, это займёт ~15 секунд');
    }

    // GET /ai-arts/{aiArt} — страница арта (здесь будет поллинг статуса)
    public function show(AIArt $aiArt)
    {
        return view('ai-arts.show', ['aiArt' => $aiArt]);
    }

    // GET /ai-arts/{aiArt}/status — JSON для поллинга JS-ом со страницы show
    public function status(AIArt $aiArt)
    {
        return response()->json([
            'status'    => $aiArt->status,
            'image_url' => $aiArt->image_url,
            'error'     => $aiArt->error,
        ]);
    }

    // POST /ai-arts/{aiArt}/place — «повесить» готовое граффити на карту.
    // Вызывается, когда пользователь выбрал точку (lat/lng заполнены изначально NULL)
    public function place(Request $request, AIArt $aiArt)
    {
        // вешать можно только то, что сгенерировано
        if ($aiArt->status !== AIArt::STATUS_READY) {
            return back()->with('error', 'Картинка ещё не готова');
        }

        $validated = $request->validate([
            'lat'     => 'required|numeric|between:-90,90',
            'lng'     => 'required|numeric|between:-180,180',
            'heading' => 'nullable|integer|between:0,359',
            'width_m' => 'nullable|numeric|between:0.5,20',
        ]);

        Point::firstOrCreate(['lat' => $validated['lat'], 'lng' => $validated['lng']]);
        $aiArt->update($validated);

        return redirect()->route('map')->with('success', 'Граффити размещено на карте');
    }

    // DELETE /ai-arts/{aiArt} — по образцу вашего ArtController::destroy
    public function destroy(AIArt $aiArt)
    {
        if ($aiArt->user_id !== auth()->id() && !auth()->user()->isModerator()) {
            abort(403, 'Недостаточно прав');
        }

        $aiArt->delete();

        return redirect()->route('map')->with('success', 'Удалено');
    }
}