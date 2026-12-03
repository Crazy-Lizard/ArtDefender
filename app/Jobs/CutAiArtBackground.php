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

class CutAiArtBackground implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;

    public function __construct(public AIArt $aiArt) {}

    public function handle(): void
    {
        $aiArt = $this->aiArt->fresh();

        $resp = Http::timeout(60)
            ->attach('file', Storage::disk('public')->get($aiArt->original_path), 'img.png')
            ->post('http://rembg:8000/remove');   // 'rembg' — имя сервиса в docker-compose

        if ($resp->failed()) {
            $aiArt->update([
                'status' => AIArt::STATUS_FAILED,
                'error'  => 'rembg error: HTTP ' . $resp->status(),
            ]);
            return;
        }

        // Итоговый PNG с прозрачным фоном — в ai-arts/, как вы и хотели
        $path = 'ai-arts/' . $aiArt->id . '.png';
        Storage::disk('public')->put($path, $resp->body());

        $aiArt->update([
            'image_path' => $path,
            'status'     => AIArt::STATUS_READY,
        ]);
    }
}
