<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One home-barangay move by a player. The cooldown policy reads this; the
 * ranking boards always recompute from the live location, so a move simply
 * re-slots the player on the next view.
 */
class PlayerLocationHistory extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'from_barangay_id',
        'to_barangay_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
