<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_arts', function (Blueprint $table) {
            // [2] `after()` — модификатор MySQL. На PostgreSQL он молча игнорируется,
            // поэтому порядок колонок в таблице не изменится. Это не ошибка, но
            // если порядок принципиален — используйте отдельную миграцию для пересоздания таблицы.
            $table->boolean('is_published')->default(false)->after('status');
            $table->string('request_status', 20)->default('pending')->after('is_published');
            $table->timestamp('published_at')->nullable()->after('request_status');
        });

        // [2a] Индекс выносим отдельным запросом: так он гарантированно создаётся
        // после добавления колонок на любой СУБД (в одном Schema::table порядок
        // команд зависит от грамматики драйвера).
        Schema::table('ai_arts', function (Blueprint $table) {
            $table->index(['is_published', 'request_status']);
        });
    }

    public function down(): void
    {
        Schema::table('ai_arts', function (Blueprint $table) {
            $table->dropIndex('ai_arts_is_published_request_status_index');
        });

        Schema::table('ai_arts', function (Blueprint $table) {
            $table->dropColumn(['is_published', 'request_status', 'published_at']);
        });
    }
};
