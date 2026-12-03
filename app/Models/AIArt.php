<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Storage;

class AIArt extends Model
{
    use SoftDeletes;

    /**
     * ВАЖНО: без этой строки Laravel искал бы таблицу 'a_i_arts'
     * (он разворачивает 'AIArt' -> 'a_i_art' -> плюрализует -> 'a_i_arts').
     * Явно указываем реальное имя таблицы.
     */
    protected $table = 'ai_arts';

    protected $fillable = [
        'prompt', 'style', 'model', 'seed', 'parameters',
        'image_path', 'original_path',
        'lat', 'lng', 'heading', 'altitude', 'width_m',
        'status', 'error', 'user_id',
    ];

    protected $casts = [
        'parameters' => 'array',     // json <-> PHP-массив автоматически
        'seed'       => 'integer',
        'altitude'   => 'decimal:2',
        'width_m'    => 'decimal:2',
    ];

    // Добавляются к JSON-представлению модели (удобно для fetch/поллинга)
    protected $appends = ['image_url', 'original_url', 'is_placed'];

    // --- Статусы конвейера генерации (константы вместо магических строк) ---
    public const STATUS_QUEUED     = 'queued';     // в очереди
    public const STATUS_GENERATING = 'generating'; // нейросеть рисует
    public const STATUS_CUTTING    = 'cutting';    // вырезаем фон
    public const STATUS_READY      = 'ready';      // готово
    public const STATUS_FAILED     = 'failed';     // упало, error заполнен

    // --- Связи ---

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    // Связь с точкой по составному ключу — по аналогии с вашей моделью Art
    public function point()
    {
        return $this->belongsTo(Point::class, ['lat', 'lng'], ['lat', 'lng']);
    }

    // --- Аксессоры ---

    // Полный URL итоговой картинки (NULL, пока не сгенерирована)
    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? Storage::url($this->image_path) : null;
    }

    public function getOriginalUrlAttribute(): ?string
    {
        return $this->original_path ? Storage::url($this->original_path) : null;
    }

    // Размещено ли на карте
    public function getIsPlacedAttribute(): bool
    {
        return $this->lat !== null && $this->lng !== null;
    }

    // --- Скоупы (переиспользуемые куски запросов) ---

    public function scopeReady($query)
    {
        return $query->where('status', self::STATUS_READY);
    }

    // для слоя на OSM-карте: только размещённые и с готовой картинкой
    public function scopeForMap($query)
    {
        return $query->ready()->whereNotNull('lat')->whereNotNull('lng');
    }
}
