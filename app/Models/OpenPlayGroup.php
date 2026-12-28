<?php

namespace App\Models;

use App\Enums\CompetitionStage;
use App\Enums\RotationStrategy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Players of chosen levels in one session, with their own courts and queue. */
class OpenPlayGroup extends Model
{
    protected $fillable = [
        'open_play_session_id',
        'name',
        'sort_order',
        'levels',
        'min_rating',
        'max_rating',
        'max_players',
        'match_format',
        'games_per_player',
        'target_score',
        'win_by',
        'score_cap',
        'time_limit_minutes',
        'playoff_config',
        'competition_stage',
        'auto_match',
        'rules',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['competition_stage' => 'qualifying'];

    protected function casts(): array
    {
        return [
            'levels' => 'array',
            'min_rating' => 'float',
            'max_rating' => 'float',
            'max_players' => 'integer',
            'games_per_player' => 'integer',
            'target_score' => 'integer',
            'win_by' => 'integer',
            'score_cap' => 'integer',
            'time_limit_minutes' => 'integer',
            'playoff_config' => 'array',
            'auto_match' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(OpenPlaySession::class, 'open_play_session_id');
    }

    public function courts(): BelongsToMany
    {
        return $this->belongsToMany(Court::class, 'open_play_session_courts', 'open_play_group_id', 'court_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(OpenPlayParticipant::class);
    }

    /** Groups run their playoffs on their own, so each has its own stage. */
    public function competitionStage(): CompetitionStage
    {
        return CompetitionStage::tryFrom((string) $this->competition_stage) ?? CompetitionStage::Qualifying;
    }

    /** @return list<int> */
    public function courtIds(): array
    {
        return $this->courts->modelKeys();
    }

    public function rotationStrategy(OpenPlaySession $session): RotationStrategy
    {
        return $this->match_format === null
            ? $session->rotationStrategy()
            : RotationStrategy::fromLegacy($this->match_format);
    }
}
