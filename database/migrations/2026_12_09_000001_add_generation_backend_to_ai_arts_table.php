<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_arts', function (Blueprint $table) {
            // [25] Выбор пользователя храним отдельно от `model`. В `model` уже
            // лежит фактическая модель, которая нарисовала картинку (flux,
            // pollinations-classic, graffiti-lora). Если писать выбор в `model`,
            // то после перегенерации через API мы потеряем информацию о том,
            // что пользователь выбирал. `generation_backend` — это маршрут
            // генерации, а `model` — фактический исполнитель.
            $table->string('generation_backend', 20)->default('api');
        });
    }

    public function down(): void
    {
        Schema::table('ai_arts', function (Blueprint $table) {
            $table->dropColumn('generation_backend');
        });
    }
};
