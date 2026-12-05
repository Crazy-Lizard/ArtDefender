<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Models\Point;
use App\Models\Art;
use App\Models\AIArt;

class MapController extends Controller
{
    //
    public function index()
    {
        $approvedArts = Art::where('request_status', 'approved')->get();

        // Формируем массив локаций для карты
        $locations = $approvedArts->map(function ($art) {
            return [
                'id' => $art->id,
                'is_ai' => false,
                // [9] В шаблоне к этому пути добавляется asset('storage/...').
                // Если в БД image_path когда-нибудь начнёт храниться уже с префиксом
                // storage/ или полным URL — картинка сломается. Надёжнее хранить
                // только относительный путь и собирать URL в одном месте (аксессор модели).
                'image_url' => $art->image_path,
                'name' => $art->creator
                    ? "{$art->art_type} by {$art->creator}"
                    : ucfirst(str_replace('-', ' ', $art->art_type)),
                'year' => $art->art_created_year,
                'description' => $art->description,
                'lat' => $art->lat,
                'lng' => $art->lng,
            ];
        })->toArray();

        // Одобренные AI-граффити — на карту тем же форматом.
        // [11] UI модерации AI-артов уже добавлен (вкладка «AI-арты» в /moderation),
        // так что ручное одобрение через tinker больше не нужно. Оставшаяся
        // проблема — карта каждый раз грузит и отдаёт все одобренные работы
        // целиком. При росте данных лучше кэшировать GeoJSON или отдавать точки
        // по bbox/зуму отдельным endpoint'ом.
        $aiLocations = AIArt::forMap()->get()->map(function ($a) {
            return [
                'id' => $a->id,
                'is_ai' => true,
                'image_url' => $a->image_path,
                'name' => 'AI: ' . \Illuminate\Support\Str::limit($a->prompt, 30),
                'year' => optional($a->created_at)->year,
                'description' => $a->prompt . ' · стиль: ' . $a->style,
                'lat' => $a->lat,
                'lng' => $a->lng,
            ];
        })->toArray();

        return view('map', ['locations' => array_merge($locations, $aiLocations)]);
    }
    
    public function checkPoint(Request $request)
    {
        $request->validate([
            'lat' => 'required|numeric',
            'lng' => 'required|numeric'
        ]);

        // Поиск существующей точки с точностью до 7 знаков
        $point = Point::firstOrCreate(
            [
                'lat' => round($request->lat, 7),
                'lng' => round($request->lng, 7)
            ]
        );

        return redirect()->route('arts.create', [
            'lat' => $point->lat,
            'lng' => $point->lng
        ]);
    }
}
