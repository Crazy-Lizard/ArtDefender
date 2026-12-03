<?php

namespace App\Jobs;

use App\Models\AIArt;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

class GenerateAiArt implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public function __construct(public AIArt $aiArt) {}

    public function handle(): void
    {
        $aiArt = $this->aiArt->fresh();   // берём свежую версию из БД, а не сериализованную
        $aiArt->update(['status' => AIArt::STATUS_GENERATING]);

        // Просим модель рисовать на белой стене — фон потом легко вырезать
        $prompt = sprintf(
            'graffiti in %s style, "%s", spray paint on plain white wall, isolated artwork, front view',
            $aiArt->style,
            $aiArt->prompt
        );

        $seed = random_int(1, 999999);

        $resp = Http::timeout(120)->get(
            'https://image.pollinations.ai/prompt/' . urlencode($prompt),
            ['width' => 1024, 'height' => 1024, 'nologo' => true, 'seed' => $seed]
        );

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
            'model'         => 'flux',
            'status'        => AIArt::STATUS_CUTTING,
        ]);

        CutAiArtBackground::dispatch($aiArt);   // цепочка: запускаем следующий шаг
    }
}
