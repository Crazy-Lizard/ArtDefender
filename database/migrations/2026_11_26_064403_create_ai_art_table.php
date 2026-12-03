<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_arts', function (Blueprint $table) {
            // --- Первичный ключ ---
            $table->id();

            // --- Промпт и параметры генерации ---
            $table->text('prompt');                          // что нарисовать (текст пользователя)
            $table->string('style', 50);                     // stencil | wildstyle | throw-up | piece
            $table->string('model', 100)->nullable();        // какая модель нарисовала (flux, sdxl...)
            $table->unsignedBigInteger('seed')->nullable();  // сид — для воспроизводимости результата
            $table->json('parameters')->nullable();          // прочие параметры пачкой (negative_prompt, steps...)

            // --- Ссылки на файлы в хранилище (диск 'public') ---
            // изначально NULL: картинок ещё нет, пока нейросеть не отработала
            $table->string('image_path')->nullable();        // ai-arts/1.png — итоговый PNG с прозрачным фоном
            $table->string('original_path')->nullable();     // ai-arts/originals/1.png — сырой рендер с белой стеной

            // --- Координаты (изначально NULL — арт ещё не размещён на карте) ---
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            // Составной FK — точно как у вашей таблицы arts, потому что PK у points составной.
            // В Postgres по умолчанию MATCH SIMPLE: если lat/lng = NULL — constraint НЕ проверяется,
            // как только оба заполнены — точка обязана существовать в points. Именно это нам и нужно.
            $table->foreign(['lat', 'lng'])->references(['lat', 'lng'])->on('points');

            // --- Привязка в AR-пространстве ---
            $table->unsignedSmallInteger('heading')->nullable(); // азимут стены 0–359 (куда "смотрит" граффити)
            $table->decimal('altitude', 8, 2)->nullable();       // высота над землёй, м
            $table->decimal('width_m', 5, 2)->default(3);        // физическая ширина граффити в метрах

            // --- Конвейер генерации ---
            $table->string('status', 20)->default('queued'); // queued|generating|cutting|ready|failed
            $table->string('error', 500)->nullable();        // текст ошибки, если что-то упало

            // --- Автор ---
            $table->foreignId('user_id')->constrained('users')->onDelete('cascade');

            $table->timestamps();     // created_at / updated_at
            $table->softDeletes();    // deleted_at — как у ваших arts

            // Индексы. ВАЖНО: FK в Postgres НЕ создаёт индекс на ссылающихся колонках,
            // поэтому индекс по координатам делаем руками — он нужен для выборки по bbox карты
            $table->index(['lat', 'lng']);
            $table->index('status');  // частый запрос "все готовые" / "все в очереди"
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_arts');
    }
};