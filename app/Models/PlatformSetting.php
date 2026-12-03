<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class PlatformSetting extends Model
{
    use HasFactory;

    protected $fillable = [
        'key',
        'value',
        'type',
        'is_public',
    ];

    protected function casts(): array
    {
        return [
            'is_public' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::saved(function (self $setting): void {
            Cache::forget("platform_setting:{$setting->key}");
        });
    }

    /**
     * Cast the raw value using the setting's type, without a cache or DB round-trip.
     */
    public function getTypedValueAttribute(): mixed
    {
        return match ($this->type) {
            'boolean' => filter_var($this->value, FILTER_VALIDATE_BOOLEAN),
            'integer' => (int) $this->value,
            'json' => json_decode($this->value, true),
            default => $this->value,
        };
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $cacheKey = "platform_setting:{$key}";

        // Only plain arrays are cached: the cache store refuses to unserialize
        // models, which would come back as incomplete objects.
        $cached = Cache::remember($cacheKey, 3600, fn (): array => static::cachePayload($key));

        if (! is_array($cached)) {
            Cache::forget($cacheKey);
            $cached = Cache::remember($cacheKey, 3600, fn (): array => static::cachePayload($key));
        }

        if (! ($cached['found'] ?? false)) {
            return $default;
        }

        return $cached['value'] ?? $default;
    }

    /**
     * @return array{found: bool, value: mixed}
     */
    private static function cachePayload(string $key): array
    {
        $setting = static::where('key', $key)->first();

        return [
            'found' => $setting !== null,
            'value' => $setting?->getTypedValueAttribute(),
        ];
    }
}
