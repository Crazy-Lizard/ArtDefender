<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\WelcomeController;
use App\Http\Controllers\MapController;
use App\Http\Controllers\ArtController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ModeratorController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\AIArtController;

Route::get('/', function () {
    return view('welcome');
});
Route::get('/welcome', [WelcomeController::class, 'index'])->name('welcome');

Route::fallback(function () {
    return redirect()->route('welcome');
});

Route::get('/map', [MapController::class, 'index'])->name('map');

Route::get('/profile/{id}', [ProfileController::class, 'index'])->middleware('web');

Route::get('/comments/{art_id}', [CommentController::class, 'index'])->name('comments.index');

Auth::routes();

Route::get('/home', [App\Http\Controllers\HomeController::class, 'index'])->name('home');

Route::group(['middleware' => ['auth']], function () {
    // Общие маршруты
    Route::post('/check-point', [MapController::class, 'checkPoint'])->name('check-point');
    Route::get('/arts/create', [ArtController::class, 'create'])->name('arts.create');
    Route::post('/arts/store', [ArtController::class, 'store'])->name('arts.store');

    Route::delete('/arts/{art}', [ArtController::class, 'destroy'])->name('arts.delete');

    Route::patch('/arts/{art}/update-field', [ArtController::class, 'updateField'])->name('arts.update-field');

    Route::get('/moderation', [ModeratorController::class, 'ModerationPanel'])->name('moderation');

    Route::get('/arts/{art}/moderate', [ModeratorController::class, 'artModerate'])->name('arts.moderate');
    Route::put('/arts/{art}/approve', [ModeratorController::class, 'artApprove'])->name('arts.approve');
    Route::put('/arts/{art}/reject', [ModeratorController::class, 'artReject'])->name('arts.reject');

    // Модерация AI-артов.
    // [13] Проверка «модератор ли это» живёт внутри контроллера, как в остальном
    // проекте. Это работает, но легко забыть в новом методе. Надёжнее — policy
    // + middleware('can:moderate,aiArt') или отдельный middleware isModerator,
    // тогда проверка не дублируется и не зависит от дисциплины разработчика.
    Route::get('/moderation/ai/{aiArt}', [ModeratorController::class, 'aiModerate'])->name('ai-arts.moderate');
    Route::put('/moderation/ai/{aiArt}/approve', [ModeratorController::class, 'aiApprove'])->name('ai-arts.approve');
    Route::put('/moderation/ai/{aiArt}/reject', [ModeratorController::class, 'aiReject'])->name('ai-arts.reject');
    
    Route::get('/arts/{art}/report', [ModeratorController::class, 'artReportCreate'])->name('reports.create');
    Route::post('/arts/{art}/report', [ModeratorController::class, 'artReportStore'])->name('reports.store');
    
    Route::delete('/reports/{report}/delete-art', [ModeratorController::class, 'resolveByDeletingArt'])->name('reports.resolve.delete-art');
    Route::patch('/reports/{report}/reject', [ModeratorController::class, 'resolveByRejectingReport'])->name('reports.resolve.reject');

    Route::post('/comments', [CommentController::class, 'store'])->name('comments.store');
    Route::put('/comments/{comment}', [CommentController::class, 'update'])->name('comments.update');
    Route::delete('/comments/{comment}', [CommentController::class, 'destroy'])->name('comments.destroy');
    Route::post('/comments/{id}/restore', [CommentController::class, 'restore'])->name('comments.restore');
});

Route::get('/arts/{art}', [ArtController::class, 'show'])->name('art.show');


// Публичные: галерея и страница работы
Route::get('/ai-arts', [AIArtController::class, 'index'])->name('ai-arts.index');
Route::get('/ai-arts/create', [AIArtController::class, 'create'])->middleware('auth')->name('ai-arts.create');
Route::get('/ai-arts/models/status', [AIArtController::class, 'modelsStatus'])->middleware('auth')->name('ai-arts.models');
Route::get('/ai-arts/{aiArt}', [AIArtController::class, 'show'])->name('ai-arts.show');

// USDZ-модель для iOS Quick Look (публичная, но контроллер проверяет права)
Route::get('/ai-arts/{aiArt}/model.usdz', [AIArtController::class, 'model'])->name('ai-arts.model');

// Авторизованные
Route::middleware('auth')->group(function () {
    Route::post('/ai-arts', [AIArtController::class, 'store'])
        ->middleware('throttle:10,1')->name('ai-arts.store');
    Route::delete('/ai-arts/{aiArt}', [AIArtController::class, 'destroy'])->name('ai-arts.destroy');

    Route::get('/ai-arts/{aiArt}/status', [AIArtController::class, 'status'])->name('ai-arts.status');
    Route::post('/ai-arts/{aiArt}/regenerate', [AIArtController::class, 'regenerate'])
        ->middleware('throttle:10,1')->name('ai-arts.regenerate');
    Route::post('/ai-arts/{aiArt}/publish', [AIArtController::class, 'publish'])->name('ai-arts.publish');
    Route::get('/ai-arts/{aiArt}/place', [AIArtController::class, 'place'])->name('ai-arts.place');
    Route::post('/ai-arts/{aiArt}/place', [AIArtController::class, 'placeStore'])->name('ai-arts.place-store');
    Route::get('/ai-arts/{aiArt}/ar', [AIArtController::class, 'ar'])->name('ai-arts.ar');
});
