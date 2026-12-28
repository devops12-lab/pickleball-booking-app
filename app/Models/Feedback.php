<?php

namespace App\Models;

use Database\Factories\FeedbackFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Private feedback from a player, owner, staff member or organizer. Only
 * Admins read it. The submitter sees its status, never the notes.
 */
class Feedback extends Model
{
    /** @use HasFactory<FeedbackFactory> */
    use HasFactory;

    protected $table = 'feedback';

    /** @var list<string> */
    public const CATEGORIES = [
        'general', 'bug', 'feature', 'ui_ux', 'performance', 'booking', 'ranking',
        'open_play', 'tournament', 'subscription', 'payment', 'other',
    ];

    /** In workflow order. */
    public const STATUSES = ['new', 'under_review', 'in_progress', 'resolved', 'closed'];

    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    public const ROLES = ['player', 'owner', 'staff', 'organizer'];

    public const PLATFORMS = ['web', 'pwa', 'android', 'ios'];

    protected $fillable = [
        'user_id',
        'submitter_role',
        'category',
        'subject',
        'message',
        'rating',
        'status',
        'priority',
        'app_version',
        'platform',
        'module_reference',
        'assigned_to',
        'resolved_by',
        'resolved_at',
        'archived_at',
    ];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'resolved_at' => 'immutable_datetime',
            'archived_at' => 'immutable_datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(FeedbackAttachment::class)->orderBy('id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(FeedbackNote::class)->orderBy('id');
    }

    public function statusChanges(): HasMany
    {
        return $this->hasMany(FeedbackStatusChange::class)->orderBy('id');
    }
}
