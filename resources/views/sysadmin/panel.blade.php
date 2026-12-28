@php
    $logo = asset(config('api-docs.logo', 'images/courtflex_logo.png'));
    $appName = (string) config('app.name', 'CourtFlex');
    $envFilename = app()->isProduction() ? '.env.docker' : '.env';
    $bootstrap = [
        'health' => $initialHealth,
        'config' => $initialConfig,
        'apiBase' => url('/sysadmin/panel/api'),
        'envFilename' => $envFilename,
        'loginUrl' => route('sysadmin.panel.login'),
    ];
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" data-theme="dark">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <meta name="robots" content="noindex, nofollow">

        <title>{{ $appName }} — System Administrator Panel</title>

        <link rel="icon" type="image/png" href="{{ $logo }}">
        <script>
            (() => {
                const stored = localStorage.getItem('sysadmin-panel-theme');
                const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
                document.documentElement.dataset.theme = stored ?? (prefersDark ? 'dark' : 'light');
            })();
        </script>

        @fonts('inter')
        @vite(['resources/css/sysadmin-panel.css', 'resources/js/sysadmin-panel.js'])
    </head>
    <body>
        <header class="topbar">
            <div class="topbar-left">
                <button type="button" class="icon-btn mobile-only" data-drawer-toggle aria-label="Toggle navigation">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 6h16M4 12h16M4 18h16" /></svg>
                </button>
                <a href="#health" class="brand" data-nav="health">
                    <img src="{{ $logo }}" alt="{{ $appName }}" class="brand-logo">
                    <span class="brand-name">{{ $appName }}</span>
                    <span class="pill pill-accent">SysAdmin</span>
                </a>
                <span class="env-tag mono">{{ strtoupper((string) config('app.env')) }}</span>
            </div>

            <div class="topbar-right">
                <span class="status-pill" data-overall-status>
                    <span class="status-dot"></span>
                    <span data-overall-status-text>Checking…</span>
                </span>

                <div class="live-control" title="Toggle real-time auto-refresh">
                    <button type="button" class="live-toggle is-on" data-live-toggle aria-pressed="true">
                        <span class="live-pulse" aria-hidden="true"></span>
                        <span data-live-label>Live</span>
                    </button>
                    <select class="live-select" data-live-interval aria-label="Refresh interval">
                        <option value="5000">5s</option>
                        <option value="10000" selected>10s</option>
                        <option value="30000">30s</option>
                    </select>
                </div>

                <button type="button" class="btn btn-ghost btn-sm" data-refresh-all title="Refresh now (R)">
                    Refresh
                </button>

                <button type="button" class="icon-btn" data-theme-toggle aria-label="Toggle theme">
                    <svg class="icon-moon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 14.5A8 8 0 0 1 9.5 4a8 8 0 1 0 10.5 10.5Z" /></svg>
                    <svg class="icon-sun" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="4" /><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4" /></svg>
                </button>

                <div class="user-menu">
                    <span class="user-name">{{ $user->name }}</span>
                    <form method="POST" action="{{ route('sysadmin.panel.logout') }}">
                        @csrf
                        <button type="submit" class="btn btn-ghost btn-sm">Sign out</button>
                    </form>
                </div>
            </div>
        </header>

        <div class="drawer-backdrop" data-drawer-backdrop hidden></div>

        <div class="shell" data-shell>
            <aside class="sidebar" data-sidebar aria-label="Operations navigation">
                <div>
                    <div class="sidebar-top">
                        <span class="nav-group-label sidebar-title">Navigation</span>
                        <button type="button" class="icon-btn desktop-only collapse-btn" data-sidebar-collapse aria-label="Collapse sidebar" title="Collapse / Expand sidebar">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M15 18l-6-6 6-6" /></svg>
                        </button>
                    </div>

                    <nav class="nav-list">
                        <div class="nav-group-label">Observability</div>
                        <button type="button" class="nav-item is-active" data-tab="health" title="System Health (1)">
                            <svg class="nav-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M22 12h-4l-3 9L9 3l-3 9H2" /></svg>
                            <span class="nav-label">System Health</span>
                        </button>
                        <button type="button" class="nav-item" data-tab="logs" title="Centralized Logs (2)">
                            <svg class="nav-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" /><path d="M14 2v6h6M16 13H8M16 17H8M10 9H8" /></svg>
                            <span class="nav-label">Centralized Logs</span>
                        </button>

                        <div class="nav-group-label">Access Control</div>
                        <button type="button" class="nav-item" data-tab="users" title="User Management (3)">
                            <svg class="nav-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2" /><circle cx="9" cy="7" r="4" /><path d="M23 21v-2a4 4 0 0 0-3-3.87" /><path d="M16 3.13a4 4 0 0 1 0 7.75" /></svg>
                            <span class="nav-label">Users</span>
                        </button>

                        <div class="nav-group-label">Disaster Recovery</div>
                        <button type="button" class="nav-item" data-tab="backups" title="Database Backups (4)">
                            <svg class="nav-icon" viewBox="0 0 24 24" aria-hidden="true"><ellipse cx="12" cy="5" rx="9" ry="3" /><path d="M21 12c0 1.66-4 3-9 3s-9-1.34-9-3" /><path d="M3 5v14c0 1.66 4 3 9 3s9-1.34 9-3V5" /></svg>
                            <span class="nav-label">Database Backups</span>
                        </button>

                        <div class="nav-group-label">Infrastructure</div>
                        <button type="button" class="nav-item" data-tab="config" title="Config &amp; {{ $envFilename }} (5)">
                            <svg class="nav-icon" viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="3" /><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9c.26.6.85 1 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" /></svg>
                            <span class="nav-label">Config &amp; {{ $envFilename }}</span>
                        </button>
                        <button type="button" class="nav-item" data-tab="ops" title="Operations &amp; Queues (6)">
                            <svg class="nav-icon" viewBox="0 0 24 24" aria-hidden="true"><polyline points="4 17 10 11 4 5" /><line x1="12" y1="19" x2="20" y2="19" /></svg>
                            <span class="nav-label">Operations &amp; Queues</span>
                        </button>
                    </nav>
                </div>

                <div class="sidebar-footer">
                    <div class="muted small">Signed in as</div>
                    <div class="mono small truncate">{{ $user->email }}</div>
                </div>
            </aside>

            <main class="content">
                <!-- TAB 1: SYSTEM HEALTH -->
                <section class="tab-panel is-active" data-panel="health">
                    <div class="section-head">
                        <div>
                            <h2>System Health &amp; Telemetry</h2>
                            <p class="muted">Real-time probes across MySQL, Redis/Cache, Storage, Queues, Scheduler, and SMTP Failover.</p>
                        </div>
                        <span class="muted small mono" data-checked-at></span>
                    </div>

                    <div class="grid grid-4" data-health-kpis></div>

                    <div class="card mt-lg">
                        <div class="card-head">
                            <h3>Real-Time Probe Latency (ms)</h3>
                            <span class="muted small mono" data-sparkline-meta>Collecting live samples…</span>
                        </div>
                        <div class="sparkline-wrap" data-latency-sparkline></div>
                    </div>

                    <div class="grid grid-2 mt-lg">
                        <div class="card">
                            <div class="card-head">
                                <h3>Service Checks</h3>
                            </div>
                            <div class="kv-list" data-health-services></div>
                        </div>
                        <div class="card">
                            <div class="card-head">
                                <h3>PHP &amp; Application Runtime</h3>
                            </div>
                            <div class="kv-list" data-health-runtime></div>
                        </div>
                    </div>
                </section>

                <!-- TAB 2: DATABASE BACKUPS -->
                <section class="tab-panel" data-panel="backups">
                    <div class="section-head">
                        <div>
                            <h2>Database Backups &amp; Schedules</h2>
                            <p class="muted">Create immediate snapshots, download or restore dumps, track restore operations, and manage automated schedules.</p>
                        </div>
                        <div class="btn-row">
                            <button type="button" class="btn btn-ghost" data-action="sweep-backups">Sweep Stuck</button>
                            <button type="button" class="btn btn-ghost" data-action="weekly-report">Send Weekly Report</button>
                            <button type="button" class="btn btn-primary" data-action="create-backup">Create Backup Now</button>
                        </div>
                    </div>

                    <div class="seg-tabs mb-md" data-backup-tabs>
                        <button type="button" class="seg-btn is-active" data-backup-tab="backups">Backups</button>
                        <button type="button" class="seg-btn" data-backup-tab="restore">Restore</button>
                    </div>

                    <div data-backup-view="backups">
                        <div class="card">
                            <div class="card-head">
                                <h3>Snapshot History</h3>
                                <div class="btn-row">
                                    <span class="muted small" data-backup-count></span>
                                    <button type="button" class="btn btn-danger btn-sm" data-action="bulk-delete-backups" hidden>Delete Selected</button>
                                </div>
                            </div>
                            <div class="table-wrap">
                                <table class="table">
                                    <thead>
                                        <tr>
                                            <th class="text-center"><input type="checkbox" data-select-all="backups" aria-label="Select all snapshots"></th>
                                            <th>Filename</th>
                                            <th>Type</th>
                                            <th>Status</th>
                                            <th>Size</th>
                                            <th>Duration</th>
                                            <th>Created</th>
                                            <th class="text-right">Actions</th>
                                        </tr>
                                    </thead>
                                    <tbody data-backups-body>
                                        <tr><td colspan="8" class="muted">Loading snapshots…</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <div class="pager" data-backups-pager hidden></div>
                        </div>

                        <div class="card mt-lg">
                            <div class="card-head">
                                <h3>Automated Schedules</h3>
                            </div>
                            <div class="table-wrap">
                                <table class="table">
                                    <thead>
                                        <tr>
                                            <th>Cadence</th>
                                            <th>Time</th>
                                            <th>Retention</th>
                                            <th>Enabled</th>
                                            <th class="text-right">Action</th>
                                        </tr>
                                    </thead>
                                    <tbody data-schedules-body>
                                        <tr><td colspan="5" class="muted">Loading schedules…</td></tr>
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <div data-backup-view="restore" hidden>
                        <div class="card">
                            <div class="card-head">
                                <h3>Recent Restores</h3>
                                <div class="btn-row">
                                    <span class="muted small" data-restores-count></span>
                                    <button type="button" class="btn btn-danger btn-sm" data-action="bulk-delete-restores" hidden>Delete Selected</button>
                                </div>
                            </div>
                            <div class="table-wrap">
                                <table class="table">
                                    <thead>
                                        <tr>
                                            <th class="text-center"><input type="checkbox" data-select-all="restores" aria-label="Select all restore logs"></th>
                                            <th>Started</th>
                                            <th>Backup</th>
                                            <th>Database</th>
                                            <th>Status</th>
                                            <th>Duration</th>
                                            <th>Triggered By</th>
                                            <th class="text-right">Details</th>
                                        </tr>
                                    </thead>
                                    <tbody data-restores-body>
                                        <tr><td colspan="8" class="muted">Loading restore history…</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <div class="pager" data-restores-pager hidden></div>
                        </div>
                    </div>
                </section>

                <!-- TAB 3: CENTRALIZED LOGS -->
                <section class="tab-panel" data-panel="logs">
                    <div class="section-head">
                        <div>
                            <h2>Centralized Logs</h2>
                            <p class="muted">Inspect audit trails, SMTP delivery logs, backup/restore history, and redacted application errors.</p>
                        </div>
                        <div class="seg-tabs" data-log-tabs>
                            <button type="button" class="seg-btn is-active" data-log-type="audit">Audit Logs</button>
                            <button type="button" class="seg-btn" data-log-type="email">Email Logs</button>
                            <button type="button" class="seg-btn" data-log-type="backups">Backup Logs</button>
                            <button type="button" class="seg-btn" data-log-type="errors">App Errors</button>
                            <button type="button" class="seg-btn" data-log-type="application">Raw Log Tail</button>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-head">
                            <div class="btn-row">
                                <input type="search" class="input input-sm" placeholder="Filter logs…" data-log-search>
                                <select class="input input-sm" data-log-level hidden>
                                    <option value="">All levels</option>
                                    <option value="error">ERROR</option>
                                    <option value="critical">CRITICAL</option>
                                    <option value="warning">WARNING</option>
                                    <option value="info">INFO</option>
                                </select>
                                <select class="input input-sm" data-log-source hidden>
                                    <option value="">All sources</option>
                                    <option value="backend">Backend</option>
                                    <option value="frontend">Frontend</option>
                                </select>
                                <button type="button" class="btn btn-ghost btn-sm" data-log-reload>Apply</button>
                                <button type="button" class="btn btn-danger btn-sm" data-action="clear-errors" hidden>Clear Errors</button>
                            </div>
                            <span class="muted small" data-log-meta></span>
                        </div>
                        <div data-log-container class="table-wrap"></div>
                        <div class="pager" data-log-pager hidden></div>
                    </div>
                </section>

                <!-- TAB 3: USER MANAGEMENT -->
                <section class="tab-panel" data-panel="users">
                    <div class="section-head">
                        <div>
                            <h2>User Management</h2>
                            <p class="muted">Create, inspect, update, and remove accounts across every role — players, owners, staff, organizers, admins, and system admins.</p>
                        </div>
                        <div class="btn-row">
                            <button type="button" class="btn btn-primary" data-action="add-user">Add User</button>
                        </div>
                    </div>

                    <div class="card">
                        <div class="card-head">
                            <div class="btn-row">
                                <input type="search" class="input input-sm" placeholder="Search name, email, phone…" data-user-search>
                                <select class="input input-sm" data-user-role-filter>
                                    <option value="">All roles</option>
                                    <option value="player">Player</option>
                                    <option value="owner">Owner</option>
                                    <option value="staff">Staff</option>
                                    <option value="organizer">Organizer</option>
                                    <option value="admin">Admin</option>
                                    <option value="sysadmin">System Admin</option>
                                </select>
                                <select class="input input-sm" data-user-status-filter>
                                    <option value="">All statuses</option>
                                    <option value="active">Active</option>
                                    <option value="suspended">Suspended</option>
                                    <option value="unverified">Unverified</option>
                                </select>
                                <button type="button" class="btn btn-ghost btn-sm" data-user-reload>Apply</button>
                            </div>
                            <span class="muted small" data-user-count></span>
                        </div>
                        <div class="table-wrap">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>User</th>
                                        <th>Roles</th>
                                        <th>Venues</th>
                                        <th>Status</th>
                                        <th>Created</th>
                                        <th class="text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody data-users-body>
                                    <tr><td colspan="6" class="muted">Loading users…</td></tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="pager" data-users-pager hidden></div>
                    </div>
                </section>

                <!-- TAB 4: CONFIG & .ENV / .ENV.DOCKER -->
                <section class="tab-panel" data-panel="config">
                    <div class="section-head">
                        <div>
                            <h2>Configuration &amp; {{ $envFilename }} Manager</h2>
                            <p class="muted">Edit live runtime configurations (stored in DB, secrets encrypted via Crypt) or export a sanitized {{ $envFilename }}.</p>
                        </div>
                        <div class="btn-row">
                            <button type="button" class="btn btn-ghost btn-sm" data-action="reset-all-config">Reset All to {{ $envFilename }}</button>
                            <button type="button" class="btn btn-primary btn-sm" data-action="export-env">Export Sanitized {{ $envFilename }}</button>
                        </div>
                    </div>

                    <div class="seg-tabs mb-md" data-cfg-tabs>
                        <button type="button" class="seg-btn is-active" data-cfg-section="general">General &amp; Docs</button>
                        <button type="button" class="seg-btn" data-cfg-section="cors_session">CORS, Sanctum &amp; Session</button>
                        <button type="button" class="seg-btn" data-cfg-section="backups">Backups &amp; Reports</button>
                        <button type="button" class="seg-btn" data-cfg-section="telegram">Telegram Bot</button>
                        <button type="button" class="seg-btn" data-cfg-section="mail">Mail &amp; Failover</button>
                        <button type="button" class="seg-btn" data-cfg-section="storage_audit">Storage &amp; Audit</button>
                        <button type="button" class="seg-btn" data-cfg-section="sync_brackets">Offline Sync &amp; Brackets</button>
                        <button type="button" class="seg-btn" data-cfg-section="infra">Infrastructure &amp; Export</button>
                    </div>

                    <!-- 1. General & Docs -->
                    <div class="card cfg-panel is-active" data-cfg-panel="general">
                        <div class="card-head">
                            <h3>General, Proxy &amp; Docs Portals</h3>
                            <button type="button" class="btn btn-ghost btn-sm" data-reset-section="general">Reset Section</button>
                        </div>
                        <form class="form-stack" data-cfg-form="general">
                            <div class="grid grid-2">
                                <div class="field"><label>Application Name</label><input type="text" name="app_name"></div>
                                <div class="field"><label>Timezone</label><input type="text" name="app_timezone" placeholder="UTC or Asia/Manila"></div>
                                <div class="field"><label>APP_URL (Backend)</label><input type="url" name="app_url" placeholder="https://api.courtflex.online"></div>
                                <div class="field"><label>FRONTEND_URL</label><input type="url" name="frontend_url" placeholder="https://courtflex.online"></div>
                                <div class="field"><label>TRUSTED_PROXIES</label><input type="text" name="trusted_proxies" placeholder="10.0.0.0/8,172.16.0.0/12"></div>
                            </div>
                            <div class="grid grid-2">
                                <label class="check-row"><input type="checkbox" name="api_docs_enabled"><span>Enable API Docs portal (/docs-api-endpoints)</span></label>
                                <label class="check-row"><input type="checkbox" name="data_model_docs_enabled"><span>Enable Data Model Docs (/docs-data-model)</span></label>
                                <label class="check-row"><input type="checkbox" name="workflow_docs_enabled"><span>Enable Workflow Docs (/docs-work-flow)</span></label>
                                <label class="check-row"><input type="checkbox" name="google_auth_enabled"><span>Enable Google Auth (GOOGLE_AUTH)</span></label>
                                <label class="check-row"><input type="checkbox" name="maintenance_mode"><span>Maintenance mode flag</span></label>
                            </div>
                            <div><button type="submit" class="btn btn-primary">Save General Settings</button></div>
                        </form>
                    </div>

                    <!-- 2. CORS, Sanctum & Session -->
                    <div class="card cfg-panel" data-cfg-panel="cors_session">
                        <div class="card-head">
                            <h3>CORS, Sanctum &amp; Session Security</h3>
                            <button type="button" class="btn btn-ghost btn-sm" data-reset-section="cors_session">Reset Section</button>
                        </div>
                        <form class="form-stack" data-cfg-form="cors_session">
                            <div class="field"><label>FRONTEND_ALLOWED_ORIGINS (comma-separated)</label><input type="text" name="frontend_allowed_origins" placeholder="https://courtflex.online,https://www.courtflex.online"></div>
                            <div class="field"><label>SANCTUM_STATEFUL_DOMAINS (comma-separated)</label><input type="text" name="sanctum_stateful_domains" placeholder="courtflex.online,www.courtflex.online,api.courtflex.online"></div>
                            <div class="grid grid-3">
                                <div class="field"><label>SANCTUM_EXPIRATION (mins)</label><input type="number" name="sanctum_expiration" min="5" max="525600"></div>
                                <div class="field"><label>CORS_MAX_AGE (seconds)</label><input type="number" name="cors_max_age" min="0" max="86400"></div>
                                <div class="field"><label>SESSION_LIFETIME (mins)</label><input type="number" name="session_lifetime" min="5" max="43200"></div>
                                <div class="field"><label>SESSION_DOMAIN</label><input type="text" name="session_domain" placeholder=".courtflex.online (blank for host-only)"></div>
                                <div class="field">
                                    <label>SESSION_SAME_SITE</label>
                                    <select name="session_same_site" class="input">
                                        <option value="lax">lax</option>
                                        <option value="strict">strict</option>
                                        <option value="none">none</option>
                                    </select>
                                </div>
                            </div>
                            <div class="grid grid-3">
                                <label class="check-row"><input type="checkbox" name="cors_supports_credentials"><span>CORS Supports Credentials</span></label>
                                <label class="check-row"><input type="checkbox" name="session_secure_cookie"><span>HTTPS-Only Secure Cookie</span></label>
                                <label class="check-row"><input type="checkbox" name="session_encrypt"><span>Encrypt Session Payloads</span></label>
                            </div>
                            <div><button type="submit" class="btn btn-primary">Save CORS &amp; Session Settings</button></div>
                        </form>
                    </div>

                    <!-- 3. Database Backups & Weekly Reports -->
                    <div class="card cfg-panel" data-cfg-panel="backups">
                        <div class="card-head">
                            <h3>Database Backups, Restore &amp; Weekly Reports</h3>
                            <button type="button" class="btn btn-ghost btn-sm" data-reset-section="backups">Reset Section</button>
                        </div>
                        <form class="form-stack" data-cfg-form="backups">
                            <div class="grid grid-3">
                                <div class="field"><label>Backup Notification Email(s) (comma-separated)</label><input type="text" name="backup_notification_email" placeholder="ops1@courtflex.online, ops2@courtflex.online"></div>
                                <div class="field"><label>Backup Timezone</label><input type="text" name="backup_timezone" placeholder="Asia/Manila"></div>
                                <div class="field"><label>Max Upload Size (KB)</label><input type="number" name="backup_max_upload_size" min="1024" max="524288"></div>
                                <div class="field">
                                    <label>Weekly Report Day</label>
                                    <select name="backup_weekly_report_day" class="input">
                                        <option value="0">Sunday</option>
                                        <option value="1">Monday</option>
                                        <option value="2">Tuesday</option>
                                        <option value="3">Wednesday</option>
                                        <option value="4">Thursday</option>
                                        <option value="5">Friday</option>
                                        <option value="6">Saturday</option>
                                    </select>
                                </div>
                                <div class="field"><label>Weekly Report Time (HH:MM)</label><input type="text" name="backup_weekly_report_time" placeholder="08:00"></div>
                            </div>
                            <div class="grid grid-2">
                                <label class="check-row"><input type="checkbox" name="backup_enabled"><span>Enable Database Backups</span></label>
                                <label class="check-row"><input type="checkbox" name="backup_execute_synchronously"><span>Execute manual backups &amp; restores immediately</span></label>
                                <label class="check-row"><input type="checkbox" name="backup_weekly_report_enabled"><span>Send weekly report summarizing daily backups</span></label>
                                <label class="check-row"><input type="checkbox" name="backup_restore_enabled"><span>Allow Database Restores</span></label>
                                <label class="check-row"><input type="checkbox" name="backup_restore_safety_backup"><span>Take automatic safety backup before restore</span></label>
                                <label class="check-row"><input type="checkbox" name="backup_restore_require_safety_backup"><span>Abort restore if safety backup fails</span></label>
                                <label class="check-row"><input type="checkbox" name="backup_restore_maintenance_mode"><span>Enable maintenance mode during restore</span></label>
                            </div>
                            <div><button type="submit" class="btn btn-primary">Save Backup Settings</button></div>
                        </form>
                    </div>

                    <!-- 4. Telegram Backup Bot -->
                    <div class="card cfg-panel" data-cfg-panel="telegram">
                        <div class="card-head">
                            <h3>Telegram Off-Site Backup Bot</h3>
                            <button type="button" class="btn btn-ghost btn-sm" data-reset-section="telegram">Reset Section</button>
                        </div>
                        <form class="form-stack" data-cfg-form="telegram">
                            <div class="grid grid-2">
                                <div class="field">
                                    <label>Bot Token <span data-secret-badge="telegram_backup_bot_token_set"></span></label>
                                    <input type="password" name="telegram_backup_bot_token" autocomplete="new-password" placeholder="Leave blank to keep existing token">
                                </div>
                                <div class="field">
                                    <label>Webhook Secret <span data-secret-badge="telegram_backup_webhook_secret_set"></span></label>
                                    <input type="password" name="telegram_backup_webhook_secret" autocomplete="new-password" placeholder="Leave blank to keep existing secret">
                                </div>
                                <div class="field"><label>Target Chat / Channel ID</label><input type="text" name="telegram_backup_chat_id" placeholder="-100xxxxxxxxxx"></div>
                                <div class="field"><label>Allowed User IDs (comma-separated)</label><input type="text" name="telegram_backup_allowed_user_ids"></div>
                                <div class="field"><label>Allowed Chat IDs (comma-separated)</label><input type="text" name="telegram_backup_allowed_chat_ids"></div>
                            </div>
                            <div class="grid grid-3">
                                <label class="check-row"><input type="checkbox" name="telegram_backup_enabled"><span>Enable Telegram Bot</span></label>
                                <label class="check-row"><input type="checkbox" name="telegram_backup_auto_upload"><span>Auto-upload backups (.sql.gz)</span></label>
                                <label class="check-row"><input type="checkbox" name="telegram_backup_notify_on_failure"><span>Notify Telegram on failure</span></label>
                            </div>
                            <div><button type="submit" class="btn btn-primary">Save Telegram Settings</button></div>
                        </form>
                    </div>

                    <!-- 5. Mail & SMTP Failover -->
                    <div class="card cfg-panel" data-cfg-panel="mail">
                        <div class="card-head">
                            <h3>Mail &amp; SMTP Failover (Mailtrap → Mailjet)</h3>
                            <button type="button" class="btn btn-ghost btn-sm" data-reset-section="mail">Reset Section</button>
                        </div>
                        <form class="form-stack" data-cfg-form="mail">
                            <div class="grid grid-3">
                                <div class="field">
                                    <label>Default Mailer</label>
                                    <select name="mail_default" class="input">
                                        <option value="failover">failover</option>
                                        <option value="smtp">smtp</option>
                                        <option value="log">log</option>
                                    </select>
                                </div>
                                <div class="field"><label>From Address</label><input type="email" name="mail_from_address"></div>
                                <div class="field"><label>From Name</label><input type="text" name="mail_from_name"></div>
                                <div class="field"><label>Failover Order</label><input type="text" name="mail_failover_order" placeholder="mailtrap,mailjet"></div>
                                <div class="field"><label>Failure Threshold</label><input type="number" name="mail_failover_failure_threshold" min="1" max="20"></div>
                                <div class="field"><label>Cooldown (seconds)</label><input type="number" name="mail_failover_cooldown_seconds" min="10" max="86400"></div>
                            </div>
                            <div class="grid grid-2">
                                <div class="field"><label>Mailtrap Host</label><input type="text" name="mailtrap_host"></div>
                                <div class="field"><label>Mailtrap Port</label><input type="number" name="mailtrap_port" min="1" max="65535"></div>
                                <div class="field"><label>Mailtrap Username</label><input type="text" name="mailtrap_username"></div>
                                <div class="field">
                                    <label>Mailtrap Password <span data-secret-badge="mailtrap_password_set"></span></label>
                                    <input type="password" name="mailtrap_password" autocomplete="new-password" placeholder="Leave blank to keep existing">
                                </div>
                                <div class="field"><label>Mailjet Host</label><input type="text" name="mailjet_host"></div>
                                <div class="field"><label>Mailjet Port</label><input type="number" name="mailjet_port" min="1" max="65535"></div>
                                <div class="field"><label>Mailjet Username</label><input type="text" name="mailjet_username"></div>
                                <div class="field">
                                    <label>Mailjet Password <span data-secret-badge="mailjet_password_set"></span></label>
                                    <input type="password" name="mailjet_password" autocomplete="new-password" placeholder="Leave blank to keep existing">
                                </div>
                            </div>
                            <label class="check-row"><input type="checkbox" name="mail_failover_health_enabled"><span>Enable automatic SMTP provider health cooldown</span></label>
                            <div class="btn-row">
                                <button type="submit" class="btn btn-primary">Save Mail Settings</button>
                            </div>
                        </form>
                        <div class="divider"></div>
                        <div class="btn-row">
                            <input type="email" class="input input-sm" data-test-email-input placeholder="recipient@example.com" value="{{ $user->email }}">
                            <button type="button" class="btn btn-ghost btn-sm" data-action="send-test-email">Send Test Email</button>
                        </div>
                    </div>

                    <!-- 6. Storage & Audit Retention -->
                    <div class="card cfg-panel" data-cfg-panel="storage_audit">
                        <div class="card-head">
                            <h3>File Storage &amp; Audit Log Retention</h3>
                            <button type="button" class="btn btn-ghost btn-sm" data-reset-section="storage_audit">Reset Section</button>
                        </div>
                        <form class="form-stack" data-cfg-form="storage_audit">
                            <div class="grid grid-2">
                                <div class="field">
                                    <label>Uploads Disk</label>
                                    <select name="uploads_disk" class="input">
                                        <option value="public">public (local storage)</option>
                                        <option value="s3">s3 (AWS S3)</option>
                                        <option value="r2">r2 (Cloudflare R2)</option>
                                    </select>
                                </div>
                                <div class="field"><label>Audit Log Retention (days)</label><input type="number" name="audit_log_retention_days" min="7" max="3650"></div>
                            </div>
                            <label class="check-row"><input type="checkbox" name="audit_log_prune_enabled"><span>Enable automatic daily audit log pruning (03:30 Asia/Manila)</span></label>
                            <div><button type="submit" class="btn btn-primary">Save Storage &amp; Audit Settings</button></div>
                        </form>
                    </div>

                    <!-- 7. Offline-First PWA Sync & Functional Brackets -->
                    <div class="card cfg-panel" data-cfg-panel="sync_brackets">
                        <div class="card-head">
                            <h3>Offline-First PWA Sync &amp; Functional Brackets</h3>
                            <button type="button" class="btn btn-ghost btn-sm" data-reset-section="sync_brackets">Reset Section</button>
                        </div>
                        <form class="form-stack" data-cfg-form="sync_brackets">
                            <label class="check-row"><input type="checkbox" name="sync_enabled"><span>Enable Offline-First PWA Synchronization API (<code>COURTFLEX_SYNC_ENABLED</code>)</span></label>
                            <label class="check-row"><input type="checkbox" name="sync_tracking_enabled"><span>Enable monotonic change-log tracking (<code>COURTFLEX_SYNC_TRACKING_ENABLED</code>)</span></label>
                            <label class="check-row"><input type="checkbox" name="brackets_enabled"><span>Enable Functional Tournament &amp; Open Play Brackets + Public Sharing (<code>COURTFLEX_BRACKETS_ENABLED</code>)</span></label>
                            <div class="grid grid-2">
                                <div class="field"><label>Minimum Client Version</label><input type="text" name="sync_min_client_version" placeholder="1.0.0"></div>
                                <div class="field"><label>Max Push Batch Size</label><input type="number" name="sync_max_push_batch" min="1" max="250"></div>
                                <div class="field"><label>Default Pull Limit</label><input type="number" name="sync_pull_limit" min="10" max="500"></div>
                                <div class="field"><label>Max Pull Limit</label><input type="number" name="sync_max_pull_limit" min="10" max="1000"></div>
                            </div>
                            <div><button type="submit" class="btn btn-primary">Save Sync &amp; Brackets Settings</button></div>
                        </form>
                    </div>

                    <!-- 8. Infrastructure (Read-Only) & Export -->
                    <div class="cfg-panel" data-cfg-panel="infra">
                        <div class="card">
                            <div class="card-head">
                                <h3>Production Readiness Checklist</h3>
                            </div>
                            <div class="checklist" data-readiness-list></div>
                        </div>

                        <div class="card mt-lg">
                            <div class="card-head">
                                <h3>Bootstrap Infrastructure (Read-Only from {{ $envFilename }})</h3>
                            </div>
                            <div class="kv-list" data-runtime-config></div>
                        </div>

                        <div class="card mt-lg" data-env-export-card hidden>
                            <div class="card-head">
                                <h3 data-env-export-title>Sanitized {{ $envFilename }} Export</h3>
                                <div class="btn-row">
                                    <button type="button" class="btn btn-ghost btn-sm" data-copy-env>Copy</button>
                                    <button type="button" class="btn btn-primary btn-sm" data-download-env>Download</button>
                                </div>
                            </div>
                            <pre class="code-block mono" data-env-export-content></pre>
                        </div>
                    </div>
                </section>

                <!-- TAB 5: OPERATIONS & QUEUES -->
                <section class="tab-panel" data-panel="ops">
                    <div class="section-head">
                        <div>
                            <h2>Operations &amp; Queue Maintenance</h2>
                            <p class="muted">Run safe administrative maintenance tasks and inspect failed queue jobs. Every action is audit-logged.</p>
                        </div>
                    </div>

                    <div class="grid grid-3">
                        <div class="card ops-card">
                            <h3>Clear Application Cache</h3>
                            <p class="muted small">Clears application cache store and compiled Blade views without disrupting OPcache.</p>
                            <button type="button" class="btn btn-ghost" data-action="cache-clear">Clear Cache</button>
                        </div>
                        <div class="card ops-card">
                            <h3>Prune Expired Audit Logs</h3>
                            <p class="muted small">Removes <code>audit_logs</code> rows older than the configured retention window.</p>
                            <div class="btn-row">
                                <button type="button" class="btn btn-ghost btn-sm" data-action="prune-dry">Dry Run</button>
                                <button type="button" class="btn btn-danger btn-sm" data-action="prune-run">Prune Now</button>
                            </div>
                        </div>
                        <div class="card ops-card">
                            <h3>Backup Maintenance</h3>
                            <p class="muted small">Sweep stuck <code>processing</code> rows or trigger the weekly daily-backup digest email now.</p>
                            <div class="btn-row">
                                <button type="button" class="btn btn-ghost btn-sm" data-action="sweep-backups">Sweep Stuck</button>
                                <button type="button" class="btn btn-ghost btn-sm" data-action="weekly-report">Send Report</button>
                            </div>
                        </div>
                    </div>

                    <div class="card mt-lg">
                        <div class="card-head">
                            <div>
                                <h3>Failed Queue Jobs</h3>
                                <span class="muted small" data-failed-jobs-count></span>
                            </div>
                            <div class="btn-row">
                                <button type="button" class="btn btn-ghost btn-sm" data-action="retry-all-jobs">Retry All</button>
                                <button type="button" class="btn btn-danger btn-sm" data-action="flush-jobs">Flush All</button>
                            </div>
                        </div>
                        <div class="table-wrap">
                            <table class="table">
                                <thead>
                                    <tr>
                                        <th>ID</th>
                                        <th>Queue</th>
                                        <th>Failed At</th>
                                        <th>Exception Summary</th>
                                        <th class="text-right">Actions</th>
                                    </tr>
                                </thead>
                                <tbody data-failed-jobs-body>
                                    <tr><td colspan="5" class="muted">Loading failed jobs…</td></tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="pager" data-failed-jobs-pager hidden></div>
                    </div>
                </section>
            </main>
        </div>

        <!-- USER CREATE/EDIT MODAL -->
        <div class="modal-backdrop" data-user-modal hidden>
            <div class="modal" role="dialog" aria-modal="true" aria-labelledby="user-modal-title">
                <h3 id="user-modal-title" data-user-modal-title>Add User</h3>
                <form data-user-form class="form-stack mt-sm" novalidate>
                    <input type="hidden" data-user-id>
                    <div class="grid grid-2">
                        <div class="field"><label>Full Name</label><input type="text" name="name" required maxlength="120"></div>
                        <div class="field"><label>Email</label><input type="email" name="email" required maxlength="190"></div>
                        <div class="field"><label>Mobile (optional)</label><input type="text" name="phone" maxlength="50"></div>
                        <div class="field">
                            <label>Role</label>
                            <select name="role" data-user-role-select>
                                <option value="player">Player</option>
                                <option value="owner">Owner</option>
                                <option value="staff">Staff</option>
                                <option value="organizer">Organizer</option>
                                <option value="admin">Admin</option>
                                <option value="sysadmin">System Admin</option>
                            </select>
                        </div>
                        <div class="field" data-user-venue-field hidden>
                            <label>Venue</label>
                            <select name="venue_id" data-user-venue-select></select>
                        </div>
                        <div class="field">
                            <label data-user-password-label>Password</label>
                            <input type="password" name="password" autocomplete="new-password" minlength="8" placeholder="At least 8 chars, letter + number">
                        </div>
                    </div>
                    <p class="small" data-user-form-error hidden></p>
                    <div class="btn-row justify-end">
                        <button type="button" class="btn btn-ghost" data-user-cancel>Cancel</button>
                        <button type="submit" class="btn btn-primary" data-user-save>Save User</button>
                    </div>
                </form>
            </div>
        </div>

        <!-- ERROR DETAIL MODAL -->
        <div class="modal-backdrop" data-error-modal hidden>
            <div class="modal" role="dialog" aria-modal="true" aria-labelledby="error-modal-title">
                <h3 id="error-modal-title">Error Detail</h3>
                <div class="kv-list mt-sm" data-error-detail></div>
                <pre class="code-block mono mt-md" data-error-stack hidden></pre>
                <div class="btn-row mt-md justify-end">
                    <button type="button" class="btn btn-danger btn-sm" data-error-delete>Delete</button>
                    <button type="button" class="btn btn-ghost btn-sm" data-error-copy-all>Copy Error</button>
                    <button type="button" class="btn btn-ghost btn-sm" data-error-copy-stack>Copy Stack</button>
                    <button type="button" class="btn btn-primary btn-sm" data-error-close>Close</button>
                </div>
            </div>
        </div>

        <!-- RESTORE CONFIRMATION MODAL -->
        <div class="modal-backdrop" data-restore-modal hidden>
            <div class="modal" role="dialog" aria-modal="true" aria-labelledby="restore-modal-title">
                <h3 id="restore-modal-title">Restore Database Snapshot</h3>
                <p class="muted small">This replaces the live database with <strong data-restore-filename></strong>. A safety backup will be taken first.</p>
                <div class="field mt-sm">
                    <label for="restore-confirm-input">Type <code>RESTORE</code> to confirm</label>
                    <input id="restore-confirm-input" type="text" data-restore-input placeholder="RESTORE">
                </div>
                <div class="btn-row mt-md justify-end">
                    <button type="button" class="btn btn-ghost" data-restore-cancel>Cancel</button>
                    <button type="button" class="btn btn-danger" data-restore-confirm>Restore Backup</button>
                </div>
            </div>
        </div>

        <div class="toast-stack" data-toasts aria-live="polite"></div>

        <script type="application/json" id="sysadmin-bootstrap">@json($bootstrap)</script>
    </body>
</html>
