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
            'feed_seen_at' => 'When the person last opened the community feed; posts after it count as new',
        ],
        'courts' => [
            'surface_type' => 'Court surface material (e.g., concrete, wood, sport court)',
        ],
        'bookings' => [
            'started_at' => 'Scheduled start time for the booking',
        ],
        'open_play_sessions' => [
            'access' => 'Who can find, open and join the session: public, unlisted (link only) or private (invited people)',
            'visibility' => 'Who can watch the live board: public, unlisted or private',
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
            'open_play_group_id' => 'Skill group the player queues in, null when not placed',
            'group_source' => 'Who placed the player (auto or host); none after the host was told nobody fits',
            'event_level' => 'Level the host set for this session only',
            'user_id' => 'The player, null for a guest without an account',
            'guest_name' => 'Name of a guest without an account',
            'invited_by' => 'Player or host who added the guest, and who pays for them',
            'substitute_for_id' => 'Participant this player took over from',
            'requested_at' => 'When the player asked to join, if the host approves players',
            'decided_at' => 'When the host answered the request',
            'decided_by' => 'Who answered the request',
            'decision_reason' => 'Why the player was declined, removed or lost the spot; shown to them',
            'offered_at' => 'When an open spot was offered to this waiting player',
            'offer_expires_at' => 'Until when the offered spot is held',
            'payment_due_at' => 'Pay by this time or the spot goes to the next player',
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
        'tournament_categories' => [
            'match_type' => 'Singles or doubles for this division, null for a plain label',
            'gender_rule' => 'Who may enter: open, men, women or mixed',
            'levels' => 'Skill levels that may enter (JSON), null takes every level',
            'min_rating' => 'Lowest player rating allowed, null for none',
            'max_rating' => 'Highest player rating allowed, null for none',
            'format' => 'Draw format of the division, null when the category is only a label',
            'capacity' => 'Most entries the division takes',
            'entry_fee' => 'Entry fee of the division, null follows the tournament',
            'game' => 'Scoring rules of the division (JSON), null follows the tournament',
            'grand_final_reset' => 'Whether the grand final is replayed when the losers bracket winner takes it',
            'status' => 'registration, in_progress, completed or cancelled',
            'cancel_reason' => 'Why the division was cancelled',
        ],
        'tournaments' => [
            'court_rules' => 'Which divisions, levels, categories, rounds and stages each court takes (JSON), null uses every court for everything',
            'grand_final_reset' => 'Whether the grand final is replayed when the losers bracket winner takes it',
        ],
        'event_invites' => [
            'source' => 'invite when the host added the person, link when they opened a link-only event',
        ],
        'event_messages' => [
            'kind' => 'message from a player, announcement from the host, or update written by CourtFlex',
            'dedupe_key' => 'Keeps the same update from being written twice',
        ],
        'event_discussion_members' => [
            'last_read_id' => 'Newest message the person has read, used for the unread count',
            'muted_at' => 'When the host stopped the person from writing in this event',
        ],
        'event_reports' => [
            'data' => 'Final report as it stood when it was built (JSON), without payments',
            'results_stamp' => 'Fingerprint of the results the report was built from',
            'version' => 'Goes up when a corrected result changes the report',
            'corrected_at' => 'When a corrected result last changed the report',
        ],
        'open_play_groups' => [
            'score_cap' => 'Score that ends a game whatever the lead, null follows the session',
            'time_limit_minutes' => 'Minutes after which the leader may be declared the winner, null follows the session',
            'playoff_config' => 'Playoff and tiebreaker settings of this group only (JSON)',
            'competition_stage' => 'How far this group is: qualifying, playoff_pending, playoffs or completed',
        ],
        'open_play_court_allocations' => [
            'hold_status' => 'Where the host stopped the court: paused, maintenance or closed',
            'hold_reason' => 'Why the host stopped the court',
        ],
        'open_play_teams' => [
            'open_play_group_id' => 'Skill group of a playoff team, null for a session-wide bracket',
            'is_playoff_team' => 'Whether the team belongs to the playoff bracket',
            'eliminated_at' => 'Timestamp when the team was knocked out of the playoffs',
        ],
        'open_play_qualification_snapshots' => [
            'open_play_group_id' => 'Skill group whose standings were locked, null for the whole session',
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
            'player_location_histories',
            'geo_locations', 'notification_preferences',
        ],
        'Bookings' => [
            'bookings', 'booking_participants', 'booking_status_histories',
            'booking_receipts', 'guest_booking_codes', 'event_court_bookings',
        ],
        'Payments' => [
            'payments', 'payment_methods', 'payment_verifications',
            'refunds', 'tournament_fee_payments', 'tournament_fee_refunds', 'tenant_payment_methods', 'organizer_payment_methods',
        ],
        'Clubs & Community' => [
            'clubs', 'club_members', 'club_invitations', 'club_membership_plans',
            'club_member_events', 'club_membership_payments', 'organizer_applications',
        ],
        'Open Play' => [
            'open_play_sessions', 'open_play_session_courts', 'open_play_cohosts', 'open_play_participants', 'open_play_groups', 'open_play_schedules', 'open_play_schedule_matches', 'event_venues',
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
            'matches', 'match_players', 'match_events', 'match_confirmations', 'match_result_submissions',
            'umpire_assignments',
            'match_rating_changes', 'match_results', 'match_result_audits',
            'rating_rules', 'rating_adjustments',
        ],
        'Advertisements' => [
            'advertisements', 'advertisement_requests',
            'advertisement_impressions', 'advertisement_clicks',
        ],
        'Community Feed' => [
            'feed_posts', 'feed_post_images', 'feed_reactions', 'feed_comments',
            'feed_reports', 'feed_restrictions', 'feed_post_tags', 'feed_shares',
        ],
        'Events' => [
            'event_invites', 'event_messages', 'event_discussion_members', 'event_reports',
        ],
        'Feedback' => [
            'feedback', 'feedback_attachments', 'feedback_notes', 'feedback_status_changes',
        ],
        'Platform & Admin' => [
            'announcements', 'app_notifications', 'audit_logs', 'form_drafts',
            'email_delivery_logs', 'email_dispatches', 'error_logs',
        ],
        'Database Management' => [
            'database_backups', 'database_backup_schedules',
            'database_restore_logs', 'database_backup_audit_logs',
        ],
        'Offline Sync' => [
            'sync_devices', 'sync_operations', 'sync_change_logs',
            'sync_conflicts', 'sync_checkpoints', 'sync_uploads', 'offline_event_holds',
        ],
        'Legal & Compliance' => [
            'legal_documents', 'legal_acceptances',
        ],
        'System' => [
            'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs',
        ],
    ],

];
