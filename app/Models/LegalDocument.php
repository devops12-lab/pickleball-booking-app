<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One version of a legal document (privacy policy or terms). Published rows
 * are the permanent record acceptances point at; drafts are editable until
 * they are published.
 */
class LegalDocument extends Model
{
    use HasFactory;

    public const TYPES = ['privacy_policy', 'terms_and_conditions'];

    protected $fillable = [
        'type',
        'version',
        'title',
        'content',
        'status',
        'effective_at',
        'published_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'effective_at' => 'date',
            'published_at' => 'datetime',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function acceptances(): HasMany
    {
        return $this->hasMany(LegalAcceptance::class, 'document_id');
    }

    /** The version currently in force for a type, if any. */
    public static function published(string $type): ?self
    {
        return static::query()
            ->where('type', $type)
            ->where('status', 'published')
            ->orderByDesc('version')
            ->first();
    }
}
