<?php

namespace App\Models;

use App\Enums\AutomationMode;
use App\Enums\CompetitionStage;
use App\Enums\RotationStrategy;
use App\Enums\SessionStatus;
use App\Models\Traits\BelongsToTenant;
use App\Models\Traits\HasEventVenue;
use App\Models\Traits\HasPublicAddress;
use App\Support\OpenPlay\HasStateMachine;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OpenPlaySession extends Model
{
    use BelongsToTenant, HasEventVenue, HasFactory, HasPublicAddress, HasStateMachine;

    protected $fillable = [
        'tenant_id',
        'venue_mode',
        'court_request_status',
        'court_request_reason',
        'organizer_type',
        'organizer_id',
        'host_id',
        'court_id',
        'title',
        'description',
        'cover_path',
        'rules',
        'cancellation_policy',
        'session_type',
        'skill_level',
        'starts_at',
        'ends_at',
        'registration_deadline',
        'max_participants',
        'min_participants',
        'series_id',
        'fee',
        'member_fee',
        'members_only',
        'status',
        'status_reason',
        'court_fee',
        'queue_version',
        'queue_config',
        'settings',
        'scoring_config',
        'scoring_rules',
        'progression_config',
        'progression_state',
        'progression_rule',
        'team_mode',
        'automation_mode',
        'automation_paused',
        'competition_stage',
        'playoff_config',
        'rounds_planned',
        'min_qualifying_games',
        'max_qualifying_games',
        'max_consecutive_games',
        'min_rest_minutes',
        'round_count',
        'current_round',
        'require_score_verification',
        'started_at',
        'paused_at',
        'completed_at',
        'dupr_enabled',
        'is_ranked',
        'skill_level_min',
        'skill_level_max',
        'slug',
        'match_format',
        'play_mode',
        'visibility',
        'share_token',
        'published_at',
        'version',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'registration_deadline' => 'datetime',
            'fee' => 'decimal:2',
            'member_fee' => 'decimal:2',
            'court_fee' => 'decimal:2',
            'members_only' => 'boolean',
            'skill_level_min' => 'decimal:1',
            'skill_level_max' => 'decimal:1',
            'max_participants' => 'integer',
            'min_participants' => 'integer',
            'queue_version' => 'integer',
            'queue_config' => 'array',
            'settings' => 'array',
            'scoring_config' => 'array',
            'scoring_rules' => 'array',
            'progression_config' => 'array',
            'progression_state' => 'array',
            'playoff_config' => 'array',
            'automation_paused' => 'boolean',
            'rounds_planned' => 'integer',
            'min_qualifying_games' => 'integer',
            'max_qualifying_games' => 'integer',
            'max_consecutive_games' => 'integer',
            'min_rest_minutes' => 'integer',
            'round_count' => 'integer',
            'current_round' => 'integer',
            'require_score_verification' => 'boolean',
            'started_at' => 'datetime',
            'paused_at' => 'datetime',
            'completed_at' => 'datetime',
            'dupr_enabled' => 'boolean',
            'is_ranked' => 'boolean',
            'published_at' => 'datetime',
            'version' => 'integer',
        ];
    }

    /**
     * Custom accessor/mutator to handle legacy status values (e.g. 'live')
     * that don't exist in the SessionStatus enum.
     */
    protected function status(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value) => $value instanceof SessionStatus
                ? $value
                : SessionStatus::fromLegacy((string) ($value ?? 'draft')),
            set: fn (mixed $value) => $value instanceof SessionStatus
                ? $value->value
                : (string) $value,
        );
    }

    protected function stateColumn(): string
    {
        return 'status';
    }

    protected function stateEnumClass(): string
    {
        return SessionStatus::class;
    }

    /**
     * Get the rotation strategy for this session.
     */
    public function rotationStrategy(): RotationStrategy
    {
        return RotationStrategy::fromLegacy($this->match_format ?? 'fair_queue');
    }

    public function automationMode(): AutomationMode
    {
        return AutomationMode::tryFrom((string) ($this->automation_mode ?? 'full_auto'))
            ?? AutomationMode::FullAuto;
    }

    public function competitionStage(): CompetitionStage
    {
        return CompetitionStage::tryFrom((string) ($this->competition_stage ?? 'qualifying'))
            ?? CompetitionStage::Qualifying;
    }

    public function qualificationSnapshots(): HasMany
    {
        return $this->hasMany(OpenPlayQualificationSnapshot::class);
    }

    public function automationLogs(): HasMany
    {
        return $this->hasMany(OpenPlayAutomationLog::class);
    }

    public function court(): BelongsTo
    {
        return $this->belongsTo(Court::class);
    }

    public function courts(): BelongsToMany
    {
        return $this->belongsToMany(Court::class, 'open_play_session_courts')
            ->withPivot('open_play_group_id')
            ->withTimestamps();
    }

    public function host(): BelongsTo
    {
        return $this->belongsTo(User::class, 'host_id');
    }

    /** People who help the host run the session. */
    public function cohosts(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'open_play_cohosts')->withTimestamps();
    }

    public function organizerClub(): BelongsTo
    {
        return $this->belongsTo(Club::class, 'organizer_id');
    }

    public function participants(): HasMany
    {
        return $this->hasMany(OpenPlayParticipant::class);
    }

    /** Skill groups; none means one queue for everyone. */
    public function groups(): HasMany
    {
        return $this->hasMany(OpenPlayGroup::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(OpenPlaySchedule::class);
    }

    public function teams(): HasMany
    {
        return $this->hasMany(OpenPlayTeam::class, 'open_play_session_id');
    }

    public function feePayments(): HasMany
    {
        return $this->hasMany(OpenPlayFeePayment::class);
    }

    public function queueGames(): HasMany
    {
        return $this->hasMany(OpenPlayQueueGame::class);
    }

    public function matches(): HasMany
    {
        return $this->hasMany(OpenPlayMatch::class);
    }

    public function courtAllocations(): HasMany
    {
        return $this->hasMany(OpenPlayCourtAllocation::class);
    }

    /** A match in this session, on the page that scores it. */
    public function matchPath(GameMatch $match): string
    {
        return "{$match->publicPath()}?session={$this->publicAddress()}";
    }

    /** Where a scorer waits for the match on a court. */
    public function courtScorePath(Court $court): string
    {
        return "/open-play/{$this->publicAddress()}{$court->publicPath()}/score";
    }

    public static function publicSection(): string
    {
        return '/sessions';
    }

    public static function publicAddressColumn(): string
    {
        return 'slug';
    }

    public function newPublicAddress(): string
    {
        return self::namedAddress((string) $this->title);
    }
}
