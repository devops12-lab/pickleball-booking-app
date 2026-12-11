<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A single captured error occurrence, either thrown by the backend or reported
 * by a CourtFlex frontend app. Each row carries a copyable `public_id`.
 *
 * @property int $id
 * @property string $public_id
 * @property string $source backend|frontend
 * @property string $level
 * @property string $message
 * @property string|null $exception_class
 * @property string|null $file
 * @property int|null $line
 * @property string|null $stack_trace
 * @property string|null $url
 * @property string|null $http_method
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property int|null $user_id
 * @property int|null $tenant_id
 * @property string|null $request_id
 * @property string $fingerprint
 * @property array<string, mixed>|null $context
 * @property Carbon $occurred_at
 */
class ErrorLog extends Model
{
    use MassPrunable;

    public const SOURCE_BACKEND = 'backend';

    public const SOURCE_FRONTEND = 'frontend';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'public_id',
        'source',
        'level',
        'message',
        'exception_class',
        'file',
        'line',
        'stack_trace',
        'url',
        'http_method',
        'ip_address',
        'user_agent',
        'user_id',
        'tenant_id',
        'request_id',
        'fingerprint',
        'context',
        'occurred_at',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'line' => 'integer',
            'context' => 'array',
            'occurred_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $log): void {
            $log->public_id ??= (string) Str::ulid();
            $log->occurred_at ??= now();
        });
    }

    /**
     * Reporting user, when the error can be tied to an account.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Prune error rows older than the retention window so the store cannot
     * grow unbounded (configured via `error-log.retention_days`).
     *
     * @return Builder<self>
     */
    public function prunable(): Builder
    {
        $days = max(1, (int) config('error-log.retention_days', 30));

        return static::query()->where('occurred_at', '<=', now()->subDays($days));
    }

    /**
     * Filter by capture source.
     */
    public function scopeSource(Builder $query, string $source): Builder
    {
        return $query->where('source', $source);
    }

    /**
     * Filter by severity level.
     */
    public function scopeLevel(Builder $query, string $level): Builder
    {
        return $query->where('level', $level);
    }

    /**
     * Full-text-ish search across message, exception class, and file.
     */
    public function scopeSearch(Builder $query, string $term): Builder
    {
        $term = mb_strtolower(trim($term));

        if ($term === '') {
            return $query;
        }

        return $query->where(function (Builder $sub) use ($term): void {
            $sub->whereRaw('LOWER(message) LIKE ?', ['%'.$term.'%'])
                ->orWhereRaw('LOWER(exception_class) LIKE ?', ['%'.$term.'%'])
                ->orWhereRaw('LOWER(file) LIKE ?', ['%'.$term.'%'])
                ->orWhereRaw('LOWER(public_id) LIKE ?', ['%'.$term.'%'])
                ->orWhereRaw('LOWER(url) LIKE ?', ['%'.$term.'%']);
        });
    }
}
