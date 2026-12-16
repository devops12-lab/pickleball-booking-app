<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MatchResultAudit extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = [
        'entity_type',
        'entity_id',
        'actor_id',
        'action',
        'previous_state',
        'new_state',
        'notes',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'entity_id' => 'integer',
            'previous_state' => 'array',
            'new_state' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
