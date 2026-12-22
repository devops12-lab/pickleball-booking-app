<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Data Model Documentation Portal
    |--------------------------------------------------------------------------
    |
    | Settings for the documentation portal served at /docs-data-model. The
    | schema is discovered by parsing migration files, so these options
    | control visibility, domain grouping and presentation.
    |
    */

    'enabled' => (bool) env('DATA_MODEL_DOCS_ENABLED', env('APP_ENV', 'production') !== 'production'),

    'path' => 'docs-data-model',

    /*
    | Extra middleware for the documentation page (it already runs in the
    | "web" group). Add "auth" or a gate middleware to make it private.
    */
    'middleware' => [],

    'title' => 'Data Model Reference',

    'subtitle' => 'Complete database schema — tables, columns, types, indexes, and foreign keys.',

    'logo' => 'images/courtflex_logo.png',

    'migrations_path' => database_path('migrations'),

    /*
    | The discovered schema is cached so repeated page loads skip the
    | migration parsing. Run "php artisan cache:clear" after adding or
    | editing migrations while caching is on.
    */
    'cache' => [
        'enabled' => (bool) env('DATA_MODEL_DOCS_CACHE', env('APP_ENV') === 'production'),
        'ttl' => 3600,
    ],

    /*
    | Domain grouping — table name patterns mapped to domain labels. Tables
    | that don't match any domain are placed into "Other".
    */
    /*
    | Per-column description overrides. Keyed as "table.column" → description.
    | These take priority over auto-generated descriptions. Only add entries
    | where the convention-based description is insufficient.
    */
    'column_descriptions' => [
        'users' => [
            'email_verified_at' => 'Timestamp when email ownership was confirmed',
        ],
        'courts' => [
            'surface_type' => 'Court surface material (e.g., concrete, wood, sport court)',
        ],
        'bookings' => [
            'started_at' => 'Scheduled start time for the booking',
        ],
        'open_play_sessions' => [
            'settings' => 'Session-level settings (JSON)',
            'scoring_config' => 'Scoring engine configuration (JSON)',
            'scoring_rules' => 'Custom scoring rules for the session (JSON)',
            'progression_config' => 'Queue progression configuration (JSON)',
            'progression_state' => 'Persisted progression state machine (JSON)',
            'progression_rule' => 'Which progression rule drives the queue',
            'team_mode' => 'How teams are formed (ad_hoc or fixed)',
            'require_score_verification' => 'Whether results need confirmation before applying',
            'automation_mode' => 'How much the session runs itself (full_auto, semi_auto or manual)',
            'automation_paused' => 'Whether automatic progression is paused',
            'competition_stage' => 'Current stage (qualifying or playoffs)',
            'playoff_config' => 'Playoff draw configuration (qualification count, third place, etc.)',
            'min_qualifying_games' => 'Minimum games a player must play to qualify for playoffs',
            'max_qualifying_games' => 'Maximum qualifying games counted per player',
            'max_consecutive_games' => 'Most games a player can play back to back before a rest',
            'min_rest_minutes' => 'Minimum minutes a player rests between games',
            'queue_config' => 'Queue engine configuration (JSON)',
            'queue_version' => 'Incremented on queue changes so clients refresh',
            'scoring_mode' => 'How results are recorded (live_scorer or receipt)',
            'scorer_user_id' => 'Assigned live scorer, null when auto-assigned',
            'scorer_tag' => 'Display tag of the assigned scorer',
        ],
        'open_play_participants' => [
            'participant_state' => 'State machine state (waiting, on_court, resting, gone)',
            'fairness_score' => 'Queue fairness score used for balanced rotation',
            'consecutive_games' => 'Games the player has played in a row',
            'rest_until' => 'Timestamp until the player must rest before rejoining the queue',
        ],
        'open_play_matches' => [
            'stage' => 'Stage of the match (qualifying or playoffs)',
            'bracket_side' => 'Bracket side in the playoff draw (winners or losers)',
            'round_name' => 'Display name of the playoff round (e.g. Semi-final)',
            'slot_index' => 'Slot within the round used for bracket ordering',
            'team_a_playoff_id' => 'Playoff team on side A',
            'team_b_playoff_id' => 'Playoff team on side B',
            'winner_next_match_id' => 'Playoff match the winner advances to',
            'winner_next_side' => 'Which slot (1 or 2) the winner fills in the next match',
            'loser_next_match_id' => 'Playoff match the loser drops to (double elimination)',
            'loser_next_side' => 'Which slot (1 or 2) the loser fills in the next match',
            'is_bye' => 'Whether the match is an automatic bye',
            'proposed_at' => 'Timestamp when automation proposed the match',
            'queued_next_at' => 'Timestamp when the match was queued for promotion',
            'processed_at' => 'Timestamp when automation processed the result',
        ],
        'open_play_teams' => [
            'is_playoff_team' => 'Whether the team belongs to the playoff bracket',
            'eliminated_at' => 'Timestamp when the team was knocked out of the playoffs',
        ],
        'open_play_qualification_snapshots' => [
            'tiebreaker_policy' => 'Tiebreaker order used when freezing standings (JSON)',
            'standings_snapshot' => 'Frozen standings with points, wins and fairness data (JSON)',
            'qualified_ids' => 'Player ids that qualified for the playoffs (JSON)',
            'qualify_count' => 'Number of players advancing to the playoffs',
            'pairing_strategy' => 'Strategy used to pair qualified players in round one',
            'frozen_by' => 'User who froze the standings, null for automation',
            'frozen_at' => 'Timestamp when the standings were frozen',
        ],
        'open_play_automation_logs' => [
            'action' => 'Automation action recorded (e.g. freeze_standings, generate_bracket)',
            'stage' => 'Competition stage the action ran in',
            'actor_id' => 'User who triggered the action, null for automation',
        ],
    ],

    'domains' => [
        'Users & Authentication' => [
            'users', 'password_reset_tokens', 'sessions', 'personal_access_tokens',
            'user_auth_providers', 'user_suspensions', 'email_verification_codes',
            'owner_signup_codes', 'user_permissions',
        ],
        'Multi-Tenancy & RBAC' => [
            'tenants', 'roles', 'permissions', 'role_permissions',
            'tenant_users', 'staff_invitations',
        ],
        'Subscriptions & Billing' => [
            'subscription_plans', 'tenant_subscriptions', 'subscription_invoices',
            'platform_settings', 'platform_payment_methods',
        ],
        'Facilities & Courts' => [
            'facilities', 'courts', 'court_operating_hours', 'court_blocked_schedules',
            'court_price_rules', 'court_images', 'court_fronts', 'venue_profiles',
            'storefront_social_links',
        ],
        'Player Profiles' => [
            'player_profiles', 'player_statistics', 'player_rankings',
            'geo_locations', 'notification_preferences',
        ],
        'Bookings' => [
            'bookings', 'booking_participants', 'booking_status_histories',
            'booking_receipts', 'guest_booking_codes',
        ],
        'Payments' => [
            'payments', 'payment_methods', 'payment_verifications',
            'refunds', 'tenant_payment_methods', 'organizer_payment_methods',
        ],
        'Clubs & Community' => [
            'clubs', 'club_members', 'club_invitations', 'club_membership_plans',
            'club_member_events', 'club_membership_payments', 'organizer_applications',
        ],
        'Open Play' => [
            'open_play_sessions', 'open_play_session_courts', 'open_play_participants',
            'open_play_matches', 'open_play_court_allocations', 'open_play_teams',
            'open_play_team_members', 'open_play_rotation_history',
            'open_play_dupr_submissions', 'open_play_queue_games',
            'open_play_fee_payments', 'open_play_fee_refunds',
            'open_play_qualification_snapshots', 'open_play_automation_logs',
        ],
        'Tournaments' => [
            'tournaments', 'tournament_categories', 'tournament_participants',
            'tournament_matches', 'tournament_brackets',
        ],
        'Matches & Scoring' => [
            'matches', 'match_players', 'match_events', 'match_confirmations',
            'match_rating_changes', 'match_results', 'match_result_audits',
            'rating_rules', 'rating_adjustments',
        ],
        'Advertisements' => [
            'advertisements', 'advertisement_requests',
            'advertisement_impressions', 'advertisement_clicks',
        ],
        'Platform & Admin' => [
            'announcements', 'app_notifications', 'audit_logs', 'form_drafts',
            'email_delivery_logs', 'error_logs',
        ],
        'Database Management' => [
            'database_backups', 'database_backup_schedules',
            'database_restore_logs', 'database_backup_audit_logs',
        ],
        'Offline Sync' => [
            'sync_devices', 'sync_operations', 'sync_change_logs',
            'sync_conflicts', 'sync_checkpoints', 'sync_uploads',
        ],
        'System' => [
            'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        ],
    ],

];
