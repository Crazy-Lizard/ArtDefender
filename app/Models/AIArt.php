<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class AIArt extends Model
{
    use SoftDeletes;

    /**
     * ВАЖНО: без этой строки Laravel искал бы таблицу 'a_i_arts'
     * (он разворачивает 'AIArt' -> 'a_i_art' -> плюрализует -> 'a_i_arts').
     * Явно указываем реальное имя таблицы.
     */
    protected $table = 'ai_arts';

    // Статусы конвейера генерации
    public const STATUS_QUEUED     = 'queued';
    public const STATUS_GENERATING = 'generating';
    public const STATUS_CUTTING    = 'cutting';
    public const STATUS_READY      = 'ready';
    public const STATUS_FAILED     = 'failed';

    // Маршрут генерации. Не путать с полем `model`: там хранится фактическая
    // модель, которая нарисовала картинку, а здесь — выбор пользователя.
    public const BACKEND_API        = 'api';
    public const BACKEND_FINE_TUNED = 'fine_tuned';

    // Статусы модерации (актуальны только после привязки к карте)
    // [12] Значение по умолчанию 'pending' смешивает два разных состояния:
    // «работа ещё не отправлена на карту» и «отправлена и ждёт модератора».
    // is_placed их частично различает, но выборка «все pending» будет включать
    // черновики и галерейные работы. Лучше сделать request_status nullable
    // (NULL = не отправлялся) или завести отдельный draft-статус.
    public const REQUEST_PENDING  = 'pending';
    public const REQUEST_APPROVED = 'approved';
    public const REQUEST_REJECTED = 'rejected';

    protected $fillable = [
        'prompt', 'style', 'model', 'seed', 'parameters',
        'image_path', 'original_path',
        'lat', 'lng', 'heading', 'altitude', 'width_m',
        'status', 'error', 'user_id',
        'is_published', 'request_status', 'published_at',
        'generation_backend',
    ];

    protected $casts = [
        'parameters'    => 'array',
        'seed'          => 'integer',
        'altitude'      => 'decimal:2',
        'width_m'       => 'decimal:2',
        'is_published'  => 'boolean',
        'published_at'  => 'datetime',
    ];

    protected $appends = ['image_url', 'original_url', 'is_placed'];

    /**
     * Варианты для селектора на форме создания. Держим подписи в модели,
     * чтобы контроллер и представление не дублировали строки.
     */
    public static function backendOptions(): array
    {
        return [
            self::BACKEND_API => [
                'label'       => 'Текущая API-модель',
                'description' => 'Внешний сервис Pollinations. Быстро, без своей GPU, но зависит от лимитов API.',
            ],
            self::BACKEND_FINE_TUNED => [
                'label'       => 'Дообученная Graffiti LoRA',
                'description' => 'Локальная SD 1.5 + LoRA на нашем сервере. Дольше, зато обучена на граффити.',
            ],
        ];
    }

    public function getGenerationBackendLabelAttribute(): string
    {
        $options = self::backendOptions();

        return $options[$this->generation_backend]['label']
            ?? $options[self::BACKEND_API]['label'];
    }

    // --- Связи ---

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /**
     * [1] ВНИМАНИЕ: Laravel НЕ поддерживает составные ключи в belongsTo().
     * Сигнатура belongsTo($related, $foreignKey, $ownerKey) принимает строки,
     * а массив игнорируется/ломает построение запроса. Связь `point` не будет
     * работать как ожидается. Сейчас она нигде не используется, поэтому
     * оставлена для совместимости. Лучше заменить её на явный метод:
     *
     *   public function point()
     *   {
     *       return Point::query()
     *           ->where('lat', $this->lat)
     *           ->where('lng', $this->lng)
     *           ->first();
     *   }
     *
     * либо не использовать связь и обращаться к Point напрямую.
     */
    public function point()
    {
        return $this->belongsTo(Point::class, ['lat', 'lng'], ['lat', 'lng']);
    }

    // --- Аксессоры ---

    public function getImageUrlAttribute(): ?string
    {
        // [10] Файлы пишутся на диск 'public'. Storage::disk('public')->url()
        // строит URL от APP_URL и ломается, если реальный origin отличается
        // (например, локально сайт на :8080, а APP_URL=http://localhost).
        // asset() берёт текущий origin и совпадает с тем, как карта уже строит
        // ссылки на картинки. Долгосрочно лучше выровнять APP_URL и использовать
        // Storage::disk('public')->url() (или CDN), чтобы не было ручной склейки.
        return $this->image_path ? asset('storage/' . ltrim($this->image_path, '/')) : null;
    }

    public function getOriginalUrlAttribute(): ?string
    {
        return $this->original_path ? asset('storage/' . ltrim($this->original_path, '/')) : null;
    }

    public function getIsPlacedAttribute(): bool
    {
        return $this->lat !== null && $this->lng !== null;
    }

    // --- Скоупы ---

    public function scopeReady($query)
    {
        return $query->where('status', self::STATUS_READY);
    }

    public function scopePublished($query)
    {
        return $query->where('is_published', true);
    }

    // Только то, что должно попадать на общую карту
    public function scopeForMap($query)
    {
        return $query->published()
            ->where('request_status', self::REQUEST_APPROVED)
            ->where('status', self::STATUS_READY)
            ->whereNotNull('image_path')
            ->whereNotNull('lat')
            ->whereNotNull('lng');
    }
}
