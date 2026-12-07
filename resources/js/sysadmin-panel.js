const bootstrapEl = document.getElementById('sysadmin-bootstrap');
const bootstrap = bootstrapEl ? JSON.parse(bootstrapEl.textContent || '{}') : {};
const API = bootstrap.apiBase || '/sysadmin/panel/api';
const ENV_FILENAME = bootstrap.envFilename || '.env';
const LOGIN_URL = bootstrap.loginUrl || '/sysadmin/login';
const CSRF = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';

const VALID_TABS = ['health', 'logs', 'backups', 'config', 'ops'];
const VALID_LOG_TYPES = ['audit', 'email', 'backups', 'application'];
const VALID_CFG_SECTIONS = ['general', 'cors_session', 'backups', 'telegram', 'mail', 'storage_audit', 'infra'];
const VALID_PER_PAGES = [10, 25, 50, 100];

const getStoredPerPage = (key, fallback = 25) => {
    const parsed = Number(localStorage.getItem(key));
    return VALID_PER_PAGES.includes(parsed) ? parsed : fallback;
};

const initialHash = window.location.hash.replace('#', '');
const storedTab = localStorage.getItem('sysadmin-active-tab');
const storedLogType = localStorage.getItem('sysadmin-active-log-type');
const storedCfgSection = localStorage.getItem('sysadmin-active-cfg-section');

let activeTab = VALID_TABS.includes(initialHash)
    ? initialHash
    : (VALID_TABS.includes(storedTab) ? storedTab : 'health');
let activeLogType = VALID_LOG_TYPES.includes(storedLogType) ? storedLogType : 'audit';
let activeCfgSection = VALID_CFG_SECTIONS.includes(storedCfgSection) ? storedCfgSection : 'general';
let activeLogPage = 1;
let logPerPage = getStoredPerPage('sysadmin-log-per-page', 25);
let backupPage = 1;
let backupPerPage = getStoredPerPage('sysadmin-backup-per-page', 25);
let failedJobsPage = 1;
let failedJobsPerPage = getStoredPerPage('sysadmin-jobs-per-page', 25);
let pendingRestoreId = null;
let liveEnabled = true;
let liveIntervalMs = 10000;
let liveTimer = null;
let searchDebounce = null;
const latencyHistory = [];

async function withLoading(btn, fn, loadingText = null) {
    if (!btn) return fn();
    const prevText = btn.textContent;
    btn.disabled = true;
    btn.classList.add('is-loading');
    if (loadingText) btn.textContent = loadingText;
    try {
        return await fn();
    } finally {
        btn.disabled = false;
        btn.classList.remove('is-loading');
        if (loadingText) btn.textContent = prevText;
    }
}

function esc(value) {
    return String(value ?? '').replace(/[&<>"']/g, (ch) => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
    }[ch]));
}

function fmtBytes(bytes) {
    if (!bytes || bytes <= 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
    return `${(bytes / 1024 ** i).toFixed(1)} ${units[i]}`;
}

function toast(message, type = 'success') {
    const stack = document.querySelector('[data-toasts]');
    if (!stack) return;
    const el = document.createElement('div');
    el.className = `toast is-${type}`;
    el.textContent = message;
    stack.appendChild(el);
    setTimeout(() => el.remove(), 4200);
}

async function api(path, options = {}) {
    const headers = {
        Accept: 'application/json',
        'X-CSRF-TOKEN': CSRF,
        ...(options.body ? { 'Content-Type': 'application/json' } : {}),
        ...(options.headers || {}),
    };
    const res = await fetch(`${API}${path}`, {
        credentials: 'same-origin',
        ...options,
        headers,
    });
    const json = await res.json().catch(() => ({}));
    if ([401, 403, 419].includes(res.status)) {
        window.location.assign(LOGIN_URL);
        throw new Error(json.message || 'Session expired. Redirecting to sign in…');
    }
    if (!res.ok) {
        throw new Error(json.message || `Request failed (${res.status})`);
    }
    return json;
}

function pill(status, label = status) {
    const key = String(status || 'unknown').toLowerCase();
    return `<span class="pill pill-${esc(key)}">${esc(String(label).toUpperCase())}</span>`;
}

function renderSparkline() {
    const wrap = document.querySelector('[data-latency-sparkline]');
    const meta = document.querySelector('[data-sparkline-meta]');
    if (!wrap || latencyHistory.length === 0) return;

    const latest = latencyHistory[latencyHistory.length - 1];
    if (meta) {
        meta.textContent = `DB: ${latest.db} ms · Cache: ${latest.cache} ms · ${latencyHistory.length} samples`;
    }

    const w = 600;
    const h = 76;
    const maxVal = Math.max(20, ...latencyHistory.flatMap((s) => [s.db, s.cache]));
    const step = latencyHistory.length > 1 ? w / (latencyHistory.length - 1) : w;

    const toPoints = (key) => latencyHistory.map((s, idx) => {
        const x = latencyHistory.length === 1 ? w / 2 : idx * step;
        const y = h - 8 - ((s[key] / maxVal) * (h - 16));
        return `${x.toFixed(1)},${y.toFixed(1)}`;
    }).join(' ');

    wrap.innerHTML = `
        <svg viewBox="0 0 ${w} ${h}" preserveAspectRatio="none" role="img" aria-label="Database and cache latency chart">
            <line x1="0" y1="${h - 8}" x2="${w}" y2="${h - 8}" stroke="var(--border)" stroke-width="1" />
            <polyline fill="none" stroke="var(--accent)" stroke-width="2.2" points="${toPoints('db')}" />
            <polyline fill="none" stroke="var(--success)" stroke-width="2.2" stroke-dasharray="4 3" points="${toPoints('cache')}" />
        </svg>
    `;
}

function renderHealth(data) {
    if (!data) return;
    const statusEl = document.querySelector('[data-overall-status]');
    const statusText = document.querySelector('[data-overall-status-text]');
    if (statusEl && statusText) {
        statusEl.dataset.state = data.overall_status;
        statusText.textContent = `System ${data.overall_status}`;
    }
    const checked = document.querySelector('[data-checked-at]');
    if (checked) checked.textContent = `Updated ${new Date(data.checked_at).toLocaleTimeString()}`;

    const c = data.checks || {};
    latencyHistory.push({
        db: Number(c.database?.latency_ms ?? 0),
        cache: Number(c.cache?.latency_ms ?? 0),
    });
    if (latencyHistory.length > 24) latencyHistory.shift();
    renderSparkline();

    const diskPct = c.disk?.used_percent ?? 0;
    const kpis = [
        { label: 'Database', value: c.database?.latency_ms != null ? `${c.database.latency_ms} ms` : 'Down', sub: `${c.database?.driver || '—'} · ${c.database?.database || ''}`, status: c.database?.status },
        { label: 'Cache / Redis', value: c.cache?.latency_ms != null ? `${c.cache.latency_ms} ms` : 'Down', sub: `Store: ${c.cache?.store || '—'} · Queue: ${c.cache?.queue_connection || '—'}`, status: c.cache?.status },
        { label: 'Storage Disk', value: c.disk?.used_percent != null ? `${diskPct}%` : '—', sub: `Free: ${fmtBytes(c.disk?.free_bytes)} / ${fmtBytes(c.disk?.total_bytes)}`, status: c.disk?.status, bar: diskPct },
        { label: 'Queue & Jobs', value: `${c.queues?.failed_jobs ?? 0} failed`, sub: `Pending: ${c.queues?.pending_jobs ?? 0} · Scheduler: ${c.scheduler?.alive ? 'Alive' : 'Idle'}`, status: c.queues?.status },
    ];

    const kpiWrap = document.querySelector('[data-health-kpis]');
    if (kpiWrap) {
        kpiWrap.innerHTML = kpis.map((k) => `
            <div class="kpi-card">
                <div class="kpi-label"><span>${esc(k.label)}</span>${pill(k.status)}</div>
                <div class="kpi-value mono">${esc(k.value)}</div>
                <div class="kpi-sub">${esc(k.sub)}</div>
                ${k.bar != null ? `<div class="progress-track"><div class="progress-fill is-${esc(k.status)}" style="width:${Math.min(100, Math.max(0, k.bar))}%"></div></div>` : ''}
            </div>
        `).join('');
    }

    const services = [
        ['Database', pill(c.database?.status)],
        ['Cache & Sessions', pill(c.cache?.status)],
        ['Scheduler Heartbeat', `${pill(c.scheduler?.status)} <span class="mono small muted">${esc(c.scheduler?.last_heartbeat_at || 'No beat yet')}</span>`],
        ['Backups', `${pill(c.backups?.status)} <span class="small muted">${c.backups?.total_snapshots ?? 0} snapshots · ${c.backups?.processing_count ?? 0} running</span>`],
        ['Mail Failover', `${pill(c.mail?.status)} <span class="small muted">${c.mail?.sent_24h ?? 0} sent / ${c.mail?.failed_24h ?? 0} failed (24h)</span>`],
    ];
    const svcEl = document.querySelector('[data-health-services]');
    if (svcEl) {
        svcEl.innerHTML = services.map(([k, v]) => `<div class="kv-row"><span>${esc(k)}</span><span>${v}</span></div>`).join('');
    }

    const r = data.runtime || {};
    const runtimeRows = [
        ['PHP Version', r.php_version],
        ['Laravel Version', r.laravel_version],
        ['Environment', r.app_env],
        ['APP_DEBUG', r.app_debug ? 'ENABLED (unsafe in prod)' : 'false'],
        ['OPcache', r.opcache_enabled ? 'Enabled' : 'Disabled'],
        ['Memory Limit', r.memory_limit],
        ['Timezone', r.timezone],
    ];
    const rtEl = document.querySelector('[data-health-runtime]');
    if (rtEl) {
        rtEl.innerHTML = runtimeRows.map(([k, v]) => `<div class="kv-row"><span class="muted">${esc(k)}</span><span class="mono">${esc(v)}</span></div>`).join('');
    }
}

async function loadHealth() {
    const res = await api('/health');
    renderHealth(res.data);
}

async function loadBackups() {
    const [backupsRes, schedulesRes] = await Promise.all([
        api(`/database-backups?page=${backupPage}&per_page=${backupPerPage}`),
        api('/backup-schedules'),
    ]);

    const rows = backupsRes.data || [];
    const meta = backupsRes.meta || {
        current_page: backupPage,
        per_page: backupPerPage,
        total: rows.length,
        last_page: 1,
    };

    if (meta.last_page >= 1 && backupPage > meta.last_page) {
        backupPage = meta.last_page;
        return loadBackups();
    }

    const countEl = document.querySelector('[data-backup-count]');
    if (countEl) countEl.textContent = `${meta.total} snapshot${meta.total === 1 ? '' : 's'}`;

    const body = document.querySelector('[data-backups-body]');
    if (body) {
        body.innerHTML = rows.length === 0
            ? '<tr><td colspan="7" class="muted">No database snapshots yet.</td></tr>'
            : rows.map((b) => `
                <tr>
                    <td class="mono small">${esc(b.filename)}</td>
                    <td>${esc(b.backup_type)}</td>
                    <td>${pill(b.status)}</td>
                    <td class="mono small">${esc(fmtBytes(b.file_size))}</td>
                    <td class="mono small">${b.duration_seconds != null ? `${b.duration_seconds}s` : '—'}</td>
                    <td class="small muted">${esc(b.created_at ? new Date(b.created_at).toLocaleString() : '—')}</td>
                    <td class="text-right">
                        <div class="btn-row justify-end">
                            ${b.status === 'completed' ? `<a class="btn btn-ghost btn-sm" href="${API}/database-backups/${b.id}/download">Download</a>` : ''}
                            ${b.status === 'completed' ? `<button type="button" class="btn btn-ghost btn-sm" data-open-restore="${b.id}" data-restore-name="${esc(b.filename)}">Restore</button>` : ''}
                            <button type="button" class="btn btn-danger btn-sm" data-delete-backup="${b.id}">Delete</button>
                        </div>
                    </td>
                </tr>
            `).join('');
    }

    renderPaginationBar(document.querySelector('[data-backups-pager]'), meta, {
        perPage: backupPerPage,
        onPageChange: (page) => {
            backupPage = page;
            loadBackups().catch((e) => toast(e.message, 'error'));
        },
        onPerPageChange: (nextPerPage) => {
            backupPerPage = nextPerPage;
            backupPage = 1;
            localStorage.setItem('sysadmin-backup-per-page', String(nextPerPage));
            loadBackups().catch((e) => toast(e.message, 'error'));
        },
    });

    const schedBody = document.querySelector('[data-schedules-body]');
    const schedRows = schedulesRes.data || [];
    if (schedBody) {
        schedBody.innerHTML = schedRows.map((s) => `
            <tr>
                <td><strong>${esc(String(s.frequency || '').toUpperCase())}</strong></td>
                <td class="mono small">${esc(s.time_of_day || '02:00')}</td>
                <td class="mono small">${esc(s.retention_count)} kept</td>
                <td>
                    <label class="switch" title="Toggle schedule">
                        <input type="checkbox" ${s.is_enabled ? 'checked' : ''} data-toggle-schedule="${s.id}">
                        <span class="switch-track"></span>
                    </label>
                </td>
                <td class="text-right">
                    <button type="button" class="btn btn-ghost btn-sm" data-run-schedule="${s.id}">Run Now</button>
                </td>
            </tr>
        `).join('');
    }
}

function buildPageRange(current, last) {
    if (last <= 7) {
        return Array.from({ length: last }, (_, idx) => idx + 1);
    }

    const pages = [1];
    const start = Math.max(2, current - 1);
    const end = Math.min(last - 1, current + 1);

    if (start > 2) pages.push('…');
    for (let p = start; p <= end; p++) pages.push(p);
    if (end < last - 1) pages.push('…');
    pages.push(last);

    return pages;
}

function renderPaginationBar(container, pagination, { perPage, onPageChange, onPerPageChange }) {
    if (!container) return;
    const total = Number(pagination?.total ?? 0);
    const current = Math.max(1, Number(pagination?.current_page ?? 1));
    const last = Math.max(1, Number(pagination?.last_page ?? 1));
    const pageSize = Math.max(1, Number(pagination?.per_page ?? perPage ?? 25));

    if (!pagination || total === 0) {
        container.hidden = true;
        container.innerHTML = '';
        return;
    }

    const from = ((current - 1) * pageSize) + 1;
    const to = Math.min(total, current * pageSize);
    const range = buildPageRange(current, last);

    container.hidden = false;
    container.innerHTML = `
        <div class="pager-summary mono">Showing <strong>${from}–${to}</strong> of <strong>${total}</strong></div>
        <div class="pager-controls">
            <label class="pager-per-page">
                <span>Rows</span>
                <select data-pager-size aria-label="Rows per page">
                    ${VALID_PER_PAGES.map((n) => `<option value="${n}" ${n === pageSize ? 'selected' : ''}>${n}</option>`).join('')}
                </select>
            </label>
            <nav class="pager-nav" aria-label="Pagination">
                <button type="button" class="pager-btn" data-pager-go="1" ${current <= 1 ? 'disabled' : ''} title="First page" aria-label="First page">&laquo;</button>
                <button type="button" class="pager-btn" data-pager-go="${current - 1}" ${current <= 1 ? 'disabled' : ''} title="Previous page" aria-label="Previous page">&lsaquo;</button>
                ${range.map((item) => item === '…'
                    ? '<span class="pager-ellipsis" aria-hidden="true">&hellip;</span>'
                    : `<button type="button" class="pager-btn mono${item === current ? ' is-active' : ''}" data-pager-go="${item}" ${item === current ? 'aria-current="page" disabled' : ''}>${item}</button>`
                ).join('')}
                <button type="button" class="pager-btn" data-pager-go="${current + 1}" ${current >= last ? 'disabled' : ''} title="Next page" aria-label="Next page">&rsaquo;</button>
                <button type="button" class="pager-btn" data-pager-go="${last}" ${current >= last ? 'disabled' : ''} title="Last page" aria-label="Last page">&raquo;</button>
            </nav>
        </div>
    `;

    container.querySelectorAll('[data-pager-go]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const target = Number(btn.dataset.pagerGo);
            if (!Number.isNaN(target) && target >= 1 && target <= last && target !== current) {
                onPageChange(target);
            }
        });
    });

    container.querySelector('[data-pager-size]')?.addEventListener('change', (e) => {
        const nextSize = Number(e.currentTarget.value);
        if (VALID_PER_PAGES.includes(nextSize) && nextSize !== pageSize) {
            onPerPageChange(nextSize);
        }
    });
}

function renderPager(pagination) {
    renderPaginationBar(document.querySelector('[data-log-pager]'), pagination, {
        perPage: logPerPage,
        onPageChange: (page) => {
            activeLogPage = page;
            loadLogs().catch((e) => toast(e.message, 'error'));
        },
        onPerPageChange: (nextPerPage) => {
            logPerPage = nextPerPage;
            activeLogPage = 1;
            localStorage.setItem('sysadmin-log-per-page', String(nextPerPage));
            loadLogs().catch((e) => toast(e.message, 'error'));
        },
    });
}

async function loadLogs() {
    const search = document.querySelector('[data-log-search]')?.value.trim() || '';
    const levelSelect = document.querySelector('[data-log-level]');
    const level = levelSelect?.value || '';
    if (levelSelect) levelSelect.hidden = activeLogType !== 'application';

    const params = new URLSearchParams();
    if (activeLogType !== 'application') {
        params.set('page', String(activeLogPage));
        params.set('per_page', String(logPerPage));
    }
    if (activeLogType === 'audit' && search) params.set('search', search);
    if (activeLogType === 'email' && search) params.set('recipient', search);
    if (activeLogType === 'application' && search) params.set('search', search);
    if (activeLogType === 'application' && level) params.set('level', level);

    const res = await api(`/logs/${activeLogType}${params.toString() ? `?${params}` : ''}`);
    const container = document.querySelector('[data-log-container]');
    const meta = document.querySelector('[data-log-meta]');
    if (!container) return;

    if (activeLogType === 'application') {
        renderPager(null);
        const entries = res.data.entries || [];
        const fileLabel = res.data.file ? `${res.data.file.split('/').pop()} · ` : '';
        if (meta) meta.textContent = `${fileLabel}${entries.length} lines · ${fmtBytes(res.data.size_bytes)}`;
        container.innerHTML = entries.length === 0
            ? `<p class="muted small">${esc(res.message || 'No log entries.')}</p>`
            : `<pre class="code-block mono">${esc(entries.join('\n'))}</pre>`;
        return;
    }

    const activePagination = activeLogType === 'backups'
        ? res.data.audit_logs?.pagination
        : res.data.pagination;

    if (activePagination && activePagination.last_page >= 1 && activeLogPage > activePagination.last_page) {
        activeLogPage = activePagination.last_page;
        return loadLogs();
    }

    if (activeLogType === 'audit') {
        const items = res.data.items || [];
        renderPager(res.data.pagination);
        if (meta) meta.textContent = `${res.data.pagination?.total ?? items.length} total · Retention: ${res.data.retention_days} days`;
        container.innerHTML = `<table class="table"><thead><tr><th>Time</th><th>Action</th><th>Entity</th><th>User</th><th>IP</th></tr></thead><tbody>${
            items.length === 0 ? '<tr><td colspan="5" class="muted">No audit logs.</td></tr>' : items.map((l) => `
                <tr>
                    <td class="small muted">${esc(new Date(l.created_at).toLocaleString())}</td>
                    <td class="mono small">${esc(l.action)}</td>
                    <td class="small">${esc(l.entity_type || '—')} ${l.entity_id ? `#${l.entity_id}` : ''}</td>
                    <td class="small">${esc(l.user?.email || 'system')}</td>
                    <td class="mono small">${esc(l.ip_address || '—')}</td>
                </tr>
            `).join('')
        }</tbody></table>`;
        return;
    }

    if (activeLogType === 'email') {
        const items = res.data.items || [];
        renderPager(res.data.pagination);
        if (meta) meta.textContent = `${res.data.pagination?.total ?? items.length} total`;
        container.innerHTML = `<table class="table"><thead><tr><th>Time</th><th>Recipient</th><th>Subject</th><th>Provider</th><th>Status</th></tr></thead><tbody>${
            items.length === 0 ? '<tr><td colspan="5" class="muted">No email delivery logs.</td></tr>' : items.map((l) => `
                <tr>
                    <td class="small muted">${esc(l.attempted_at ? new Date(l.attempted_at).toLocaleString() : '—')}</td>
                    <td class="mono small">${esc(l.recipient)}</td>
                    <td class="small">${esc(l.subject)}</td>
                    <td class="mono small">${esc(l.provider)}</td>
                    <td>${pill(l.status === 'sent' ? 'healthy' : 'failed', l.status)}</td>
                </tr>
            `).join('')
        }</tbody></table>`;
        return;
    }

    const auditItems = res.data.audit_logs?.items || [];
    renderPager(res.data.audit_logs?.pagination);
    if (meta) meta.textContent = `${res.data.audit_logs?.pagination?.total ?? auditItems.length} backup events`;
    container.innerHTML = `<table class="table"><thead><tr><th>Time</th><th>Action</th><th>Backup ID</th><th>Details</th></tr></thead><tbody>${
        auditItems.length === 0 ? '<tr><td colspan="4" class="muted">No backup audit logs.</td></tr>' : auditItems.map((l) => `
            <tr>
                <td class="small muted">${esc(new Date(l.created_at).toLocaleString())}</td>
                <td class="mono small">${esc(l.action)}</td>
                <td class="mono small">${esc(l.database_backup_id ?? '—')}</td>
                <td class="small muted">${esc(JSON.stringify(l.metadata || {}))}</td>
            </tr>
        `).join('')
    }</tbody></table>`;
}

function renderConfig(data) {
    if (!data) return;
    const checksEl = document.querySelector('[data-readiness-list]');
    if (checksEl) {
        checksEl.innerHTML = (data.readiness_checks || []).map((c) => `
            <div class="check-item">
                ${pill(c.passed ? 'healthy' : (c.severity === 'high' ? 'failed' : 'degraded'), c.passed ? 'PASS' : c.severity)}
                <span>${esc(c.message)}</span>
            </div>
        `).join('');
    }

    const ov = data.editable_overrides || {};
    document.querySelectorAll('[data-cfg-form]').forEach((form) => {
        Object.entries(ov).forEach(([key, val]) => {
            const input = form.elements.namedItem(key);
            if (!input) return;
            if (input.type === 'checkbox') {
                input.checked = Boolean(val);
            } else {
                input.value = val ?? '';
            }
        });
    });

    const secrets = data.secrets || {};
    document.querySelectorAll('[data-secret-badge]').forEach((el) => {
        const isSet = Boolean(secrets[el.dataset.secretBadge]);
        el.innerHTML = pill(isSet ? 'healthy' : 'degraded', isSet ? 'SET' : 'UNSET');
    });

    const rt = data.runtime || {};
    const rows = [
        ['APP_ENV / APP_DEBUG', `${rt.app?.env} · debug=${rt.app?.debug}`],
        ['APP_KEY', rt.app?.key_configured ? '•••••••• (configured)' : 'MISSING'],
        ['DB_CONNECTION / HOST / DB', `${rt.database?.default} · ${rt.database?.host} · ${rt.database?.database}`],
        ['DB_PASSWORD', rt.database?.password_configured ? '•••••••• (configured)' : 'not set'],
        ['CACHE_STORE / QUEUE', `${rt.cache_session_queue?.cache_store} · ${rt.cache_session_queue?.queue_connection}`],
        ['SESSION_DRIVER / STORE', `${rt.cache_session_queue?.session_driver} (${rt.cache_session_queue?.session_store ?? 'default'})`],
        ['REDIS_PASSWORD', rt.cache_session_queue?.redis_password_configured ? '•••••••• (configured)' : 'not set'],
        ['GOOGLE_AUTH', `${rt.google_auth?.enabled ? 'true (enabled)' : 'false (disabled)'} · client_id=${rt.google_auth?.client_id_configured ? 'set' : 'unset'}`],
    ];
    const rtEl = document.querySelector('[data-runtime-config]');
    if (rtEl) {
        rtEl.innerHTML = rows.map(([k, v]) => `<div class="kv-row"><span class="muted small">${esc(k)}</span><span class="mono small">${esc(v)}</span></div>`).join('');
    }
}

function switchCfgSection(section) {
    if (!VALID_CFG_SECTIONS.includes(section)) section = 'general';
    activeCfgSection = section;
    localStorage.setItem('sysadmin-active-cfg-section', section);
    document.querySelectorAll('[data-cfg-section]').forEach((b) => b.classList.toggle('is-active', b.dataset.cfgSection === section));
    document.querySelectorAll('[data-cfg-panel]').forEach((p) => p.classList.toggle('is-active', p.dataset.cfgPanel === section));
}

async function loadConfig() {
    const res = await api('/config');
    renderConfig(res.data);
}

async function loadFailedJobs() {
    const res = await api(`/ops/failed-jobs?page=${failedJobsPage}&per_page=${failedJobsPerPage}`);
    const items = res.data.items || [];
    const pagination = res.data.pagination || {
        current_page: failedJobsPage,
        per_page: failedJobsPerPage,
        total: Number(res.data.total ?? items.length),
        last_page: 1,
    };

    if (pagination.last_page >= 1 && failedJobsPage > pagination.last_page) {
        failedJobsPage = pagination.last_page;
        return loadFailedJobs();
    }

    const countEl = document.querySelector('[data-failed-jobs-count]');
    if (countEl) countEl.textContent = `${pagination.total} failed job${pagination.total === 1 ? '' : 's'}`;

    const body = document.querySelector('[data-failed-jobs-body]');
    if (!body) return;
    body.innerHTML = items.length === 0
        ? '<tr><td colspan="5" class="muted">No failed jobs. Queue is clean.</td></tr>'
        : items.map((j) => `
            <tr>
                <td class="mono small">${esc(j.id)}</td>
                <td class="mono small">${esc(j.queue)}</td>
                <td class="small muted">${esc(j.failed_at)}</td>
                <td class="small">${esc(j.summary)}</td>
                <td class="text-right">
                    <div class="btn-row justify-end">
                        <button type="button" class="btn btn-ghost btn-sm" data-retry-job="${esc(j.uuid || j.id)}">Retry</button>
                        <button type="button" class="btn btn-danger btn-sm" data-forget-job="${esc(j.uuid || j.id)}">Delete</button>
                    </div>
                </td>
            </tr>
        `).join('');

    renderPaginationBar(document.querySelector('[data-failed-jobs-pager]'), pagination, {
        perPage: failedJobsPerPage,
        onPageChange: (page) => {
            failedJobsPage = page;
            loadFailedJobs().catch((e) => toast(e.message, 'error'));
        },
        onPerPageChange: (nextPerPage) => {
            failedJobsPerPage = nextPerPage;
            failedJobsPage = 1;
            localStorage.setItem('sysadmin-jobs-per-page', String(nextPerPage));
            loadFailedJobs().catch((e) => toast(e.message, 'error'));
        },
    });
}

function setDrawer(open) {
    document.querySelector('[data-sidebar]')?.classList.toggle('is-open', open);
    const backdrop = document.querySelector('[data-drawer-backdrop]');
    if (backdrop) backdrop.hidden = !open;
}

function refreshActiveTab(silent = false) {
    const onError = (e) => { if (!silent) toast(e.message, 'error'); };
    if (activeTab === 'health') loadHealth().catch(onError);
    if (activeTab === 'backups') loadBackups().catch(onError);
    if (activeTab === 'logs') loadLogs().catch(onError);
    if (activeTab === 'config' && !silent) loadConfig().catch(onError);
    if (activeTab === 'ops') loadFailedJobs().catch(onError);
}

function restartLivePolling() {
    if (liveTimer) clearInterval(liveTimer);
    if (!liveEnabled) return;
    liveTimer = setInterval(() => {
        if (!document.hidden) refreshActiveTab(true);
    }, liveIntervalMs);
}

function switchTab(tab) {
    if (!VALID_TABS.includes(tab)) tab = 'health';
    activeTab = tab;
    localStorage.setItem('sysadmin-active-tab', tab);
    if (window.location.hash !== `#${tab}`) {
        history.replaceState(null, '', `#${tab}`);
    }
    document.querySelectorAll('[data-tab]').forEach((b) => b.classList.toggle('is-active', b.dataset.tab === tab));
    document.querySelectorAll('[data-panel]').forEach((p) => p.classList.toggle('is-active', p.dataset.panel === tab));
    setDrawer(false);
    refreshActiveTab(false);
}

// Restore collapsed sidebar state & remembered log sub-tab
const shellEl = document.querySelector('[data-shell]');
if (shellEl && localStorage.getItem('sysadmin-sidebar-collapsed') === 'true') {
    shellEl.classList.add('is-collapsed');
}
document.querySelector('[data-sidebar-collapse]')?.addEventListener('click', () => {
    if (!shellEl) return;
    const collapsed = shellEl.classList.toggle('is-collapsed');
    localStorage.setItem('sysadmin-sidebar-collapsed', String(collapsed));
});

document.querySelectorAll('[data-log-type]').forEach((b) => {
    b.classList.toggle('is-active', b.dataset.logType === activeLogType);
});

// Initial render + restore remembered tab/section + start real-time polling
renderHealth(bootstrap.health);
renderConfig(bootstrap.config);
switchCfgSection(activeCfgSection);
switchTab(activeTab);
restartLivePolling();

document.addEventListener('visibilitychange', () => {
    if (!document.hidden && liveEnabled) refreshActiveTab(true);
});

// Live toggle & interval
document.querySelector('[data-live-toggle]')?.addEventListener('click', (e) => {
    liveEnabled = !liveEnabled;
    e.currentTarget.classList.toggle('is-on', liveEnabled);
    e.currentTarget.setAttribute('aria-pressed', String(liveEnabled));
    const label = document.querySelector('[data-live-label]');
    if (label) label.textContent = liveEnabled ? 'Live' : 'Paused';
    restartLivePolling();
    toast(liveEnabled ? `Real-time polling resumed (${liveIntervalMs / 1000}s).` : 'Real-time polling paused.');
});

document.querySelector('[data-live-interval]')?.addEventListener('change', (e) => {
    liveIntervalMs = Number(e.currentTarget.value || 10000);
    restartLivePolling();
    toast(`Refresh interval set to ${liveIntervalMs / 1000}s.`);
});

// Navigation, Drawer & Theme
document.querySelectorAll('[data-tab]').forEach((btn) => btn.addEventListener('click', () => switchTab(btn.dataset.tab)));
document.querySelector('[data-drawer-toggle]')?.addEventListener('click', () => {
    const isOpen = document.querySelector('[data-sidebar]')?.classList.contains('is-open');
    setDrawer(!isOpen);
});
document.querySelector('[data-drawer-backdrop]')?.addEventListener('click', () => setDrawer(false));

document.querySelector('[data-theme-toggle]')?.addEventListener('click', () => {
    const next = document.documentElement.dataset.theme === 'dark' ? 'light' : 'dark';
    document.documentElement.dataset.theme = next;
    localStorage.setItem('sysadmin-panel-theme', next);
});
document.querySelector('[data-refresh-all]')?.addEventListener('click', () => refreshActiveTab(false));

// Keyboard shortcuts (1-5 tabs, R refresh, Esc close modal/drawer)
document.addEventListener('keydown', (e) => {
    if (e.target && ['INPUT', 'TEXTAREA', 'SELECT'].includes(e.target.tagName)) return;
    const tabs = ['health', 'logs', 'backups', 'config', 'ops'];
    if (e.key >= '1' && e.key <= '5') switchTab(tabs[Number(e.key) - 1]);
    if (e.key === 'r' || e.key === 'R') refreshActiveTab(false);
    if (e.key === 'Escape') {
        setDrawer(false);
        const modal = document.querySelector('[data-restore-modal]');
        if (modal) modal.hidden = true;
    }
});

// Logs controls (debounced search, level select, pagination)
document.querySelectorAll('[data-log-type]').forEach((btn) => btn.addEventListener('click', () => {
    activeLogType = btn.dataset.logType;
    activeLogPage = 1;
    localStorage.setItem('sysadmin-active-log-type', activeLogType);
    document.querySelectorAll('[data-log-type]').forEach((b) => b.classList.toggle('is-active', b === btn));
    loadLogs().catch((e) => toast(e.message, 'error'));
}));
document.querySelector('[data-log-reload]')?.addEventListener('click', () => { activeLogPage = 1; loadLogs().catch((e) => toast(e.message, 'error')); });
document.querySelector('[data-log-level]')?.addEventListener('change', () => loadLogs().catch((e) => toast(e.message, 'error')));
document.querySelector('[data-log-search]')?.addEventListener('input', () => {
    clearTimeout(searchDebounce);
    searchDebounce = setTimeout(() => { activeLogPage = 1; loadLogs().catch((e) => toast(e.message, 'error')); }, 300);
});

// Config sub-tabs & section forms
document.querySelectorAll('[data-cfg-section]').forEach((btn) => btn.addEventListener('click', () => switchCfgSection(btn.dataset.cfgSection)));

document.querySelectorAll('[data-cfg-form]').forEach((form) => {
    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const submitBtn = form.querySelector('button[type="submit"]');
        const payload = {};

        Array.from(form.elements).forEach((el) => {
            if (!el.name) return;
            if (el.type === 'checkbox') {
                payload[el.name] = el.checked;
            } else if (el.type === 'number') {
                if (el.value !== '') payload[el.name] = Number(el.value);
            } else if (el.type === 'password') {
                if (el.value.trim() !== '') payload[el.name] = el.value.trim();
            } else {
                payload[el.name] = el.value.trim();
            }
        });

        try {
            await withLoading(submitBtn, async () => {
                const res = await api('/config', {
                    method: 'PATCH',
                    body: JSON.stringify(payload),
                });
                form.querySelectorAll('input[type="password"]').forEach((p) => { p.value = ''; });
                renderConfig(res.data);
                toast(res.message || 'Configuration saved and applied.');
            }, 'Saving…');
        } catch (err) {
            toast(err.message, 'error');
        }
    });
});

// Interactive schedule toggle
document.addEventListener('change', async (e) => {
    const toggle = e.target.closest('[data-toggle-schedule]');
    if (!toggle) return;
    try {
        await api(`/backup-schedules/${toggle.dataset.toggleSchedule}`, {
            method: 'PATCH',
            body: JSON.stringify({ is_enabled: toggle.checked }),
        });
        toast(`Backup schedule ${toggle.checked ? 'enabled' : 'disabled'}.`);
    } catch (err) {
        toggle.checked = !toggle.checked;
        toast(err.message, 'error');
    }
});

// Click actions
document.addEventListener('click', async (e) => {
    const target = e.target.closest('button');
    if (!target) return;

    try {
        if (target.dataset.action === 'create-backup') {
            await withLoading(target, async () => {
                const res = await api('/database-backups', { method: 'POST', body: JSON.stringify({ notes: 'Triggered from SysAdmin Panel' }) });
                toast(res.message || 'Backup completed.');
                await loadBackups();
            }, 'Backing up…');
        } else if (target.dataset.action === 'sweep-backups') {
            await withLoading(target, async () => {
                const res = await api('/ops/backups/sweep', { method: 'POST' });
                toast(res.data?.output || res.message);
                if (activeTab === 'backups') await loadBackups();
            }, 'Sweeping…');
        } else if (target.dataset.action === 'weekly-report') {
            await withLoading(target, async () => {
                const res = await api('/ops/backups/weekly-report', { method: 'POST' });
                toast(res.data?.output || res.message);
            }, 'Sending…');
        } else if (target.dataset.action === 'cache-clear') {
            await withLoading(target, async () => {
                const res = await api('/ops/cache-clear', { method: 'POST' });
                toast(res.message);
            }, 'Clearing…');
        } else if (target.dataset.action === 'prune-dry' || target.dataset.action === 'prune-run') {
            const pretend = target.dataset.action === 'prune-dry';
            await withLoading(target, async () => {
                const res = await api('/ops/audit-logs/prune', { method: 'POST', body: JSON.stringify({ pretend }) });
                toast(res.data?.output || res.message);
            }, pretend ? 'Checking…' : 'Pruning…');
        } else if (target.dataset.action === 'export-env') {
            await withLoading(target, async () => {
                const res = await api('/config/env-docker-template');
                switchCfgSection('infra');
                const card = document.querySelector('[data-env-export-card]');
                const title = document.querySelector('[data-env-export-title]');
                const pre = document.querySelector('[data-env-export-content]');
                if (card && pre) {
                    const fname = res.data.filename || ENV_FILENAME;
                    if (title) title.textContent = `Sanitized ${fname} Export`;
                    pre.dataset.filename = fname;
                    pre.textContent = res.data.content;
                    card.hidden = false;
                    card.scrollIntoView({ behavior: 'smooth' });
                }
            }, 'Exporting…');
        } else if (target.dataset.action === 'send-test-email') {
            const recipient = document.querySelector('[data-test-email-input]')?.value.trim() || '';
            if (!recipient) { toast('Enter a recipient email address first.', 'error'); return; }
            await withLoading(target, async () => {
                const res = await api('/config/test-email', { method: 'POST', body: JSON.stringify({ recipient }) });
                toast(res.message || 'Test email sent.');
            }, 'Sending…');
        } else if (target.dataset.action === 'reset-all-config' || target.dataset.resetSection) {
            const section = target.dataset.resetSection || null;
            if (!window.confirm(`Reset ${section ? `the "${section}" section` : 'ALL configuration overrides'} back to ${ENV_FILENAME} defaults?`)) return;
            await withLoading(target, async () => {
                const res = await api('/config/reset', { method: 'POST', body: JSON.stringify({ section }) });
                if (res.data?.snapshot) renderConfig(res.data.snapshot);
                toast(res.message || 'Configuration reset.');
            }, 'Resetting…');
        } else if (target.hasAttribute('data-copy-env')) {
            const pre = document.querySelector('[data-env-export-content]');
            await navigator.clipboard.writeText(pre?.textContent || '');
            toast(`Copied sanitized ${pre?.dataset.filename || ENV_FILENAME} to clipboard.`);
        } else if (target.hasAttribute('data-download-env')) {
            const pre = document.querySelector('[data-env-export-content]');
            const blob = new Blob([pre?.textContent || ''], { type: 'text/plain;charset=utf-8' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `${pre?.dataset.filename || ENV_FILENAME}.sanitized`;
            a.click();
            URL.revokeObjectURL(url);
            toast(`Downloaded ${a.download}`);
        } else if (target.dataset.openRestore) {
            pendingRestoreId = target.dataset.openRestore;
            document.querySelector('[data-restore-filename]').textContent = target.dataset.restoreName || `#${pendingRestoreId}`;
            document.querySelector('[data-restore-input]').value = '';
            document.querySelector('[data-restore-modal]').hidden = false;
        } else if (target.hasAttribute('data-restore-cancel')) {
            pendingRestoreId = null;
            document.querySelector('[data-restore-modal]').hidden = true;
        } else if (target.hasAttribute('data-restore-confirm') && pendingRestoreId) {
            const confirmation = document.querySelector('[data-restore-input]').value.trim();
            await withLoading(target, async () => {
                const res = await api(`/database-backups/${pendingRestoreId}/restore`, {
                    method: 'POST',
                    body: JSON.stringify({ confirmation, acknowledge: true }),
                });
                document.querySelector('[data-restore-modal]').hidden = true;
                toast(res.message || 'Database restored.');
                await loadBackups();
            }, 'Restoring…');
        } else if (target.dataset.deleteBackup) {
            if (!window.confirm('Delete this backup snapshot permanently?')) return;
            await withLoading(target, async () => {
                await api(`/database-backups/${target.dataset.deleteBackup}`, { method: 'DELETE' });
                toast('Backup deleted.');
                await loadBackups();
            }, 'Deleting…');
        } else if (target.dataset.runSchedule) {
            await withLoading(target, async () => {
                await api(`/backup-schedules/${target.dataset.runSchedule}/run`, { method: 'POST' });
                toast('Scheduled backup triggered.');
                await loadBackups();
            }, 'Running…');
        } else if (target.dataset.retryJob) {
            await withLoading(target, async () => {
                await api(`/ops/failed-jobs/${target.dataset.retryJob}/retry`, { method: 'POST' });
                toast('Job queued for retry.');
                await loadFailedJobs();
            }, 'Retrying…');
        } else if (target.dataset.forgetJob) {
            await withLoading(target, async () => {
                await api(`/ops/failed-jobs/${target.dataset.forgetJob}`, { method: 'DELETE' });
                toast('Failed job removed.');
                await loadFailedJobs();
            }, 'Removing…');
        } else if (target.dataset.action === 'retry-all-jobs') {
            await withLoading(target, async () => {
                await api('/ops/failed-jobs/all/retry', { method: 'POST' });
                toast('Retrying all failed jobs.');
                await loadFailedJobs();
            }, 'Retrying…');
        } else if (target.dataset.action === 'flush-jobs') {
            if (!window.confirm('Flush all failed jobs?')) return;
            await withLoading(target, async () => {
                await api('/ops/failed-jobs/all', { method: 'DELETE' });
                toast('All failed jobs flushed.');
                await loadFailedJobs();
            }, 'Flushing…');
        }
    } catch (err) {
        toast(err.message, 'error');
    }
});
