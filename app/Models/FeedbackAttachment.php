<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A screenshot sent with feedback, stored on the private disk.
 */
class FeedbackAttachment extends Model
{
    /** The private disk. Files here have no public address. */
    public const DISK = 'local';

    public const DIRECTORY = 'feedback';

    protected $fillable = [
        'feedback_id',
        'path',
        'mime',
        'size',
        'width',
        'height',
    ];

    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
        ];
    }

    public function feedback(): BelongsTo
    {
        return $this->belongsTo(Feedback::class);
    }
}
