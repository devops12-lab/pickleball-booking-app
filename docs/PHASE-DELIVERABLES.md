# CourtFlex Enhancement — Consolidated Deliverables

**Scope:** Phases 1–6 of the enhancement brief, implemented in five verified passes.
**Date:** 23 Dec 2026. **Status:** all phases implemented, tested, and live-verified.

---

## 1. Codebase audit summary

### Backend (Laravel 13.48, Sanctum, PHP 8.5)
- **Architecture:** versioned route files (`compat.php` = SPA contract, `open-play.php` = v2,
  `public.php` = login-free reads, `admin.php`, `owners/staff/players.php`), `App\Support\Compat`
  as the single payload-contract layer, service classes for domain logic.
- **Data model:** 105 tables, all migrations run; geo locations use string PSGC ids
  (country → region → province → city → barangay); ELO ratings in `player_statistics`;
  one rating per player per format.
- **Auth/authz:** Sanctum sessions + `role:` middleware per portal; `X-Tenant-ID` header
  resolves tenant context (`IdentifyTenant` + `EnsureTenantAccess`); platform admin gate via
  `denyUnlessPlatformAdmin`.
- **Docs portals (pre-existing, extended):** `/docs-api-endpoints`, `/docs-data-model`,
  `/docs-work-flow`.

### Frontend (React 19 + Vite, TanStack Query, zod, MSW mocks)
- Monorepo: `packages/api` (contract + hooks), `packages/ui`, `packages/features`,
  apps: `player` (PWA), `portal` (venue/organizer), `admin` (Super Admin).
- Offline sync: Dexie (IndexedDB) sync queue — **structurally separate from service-worker
  caches**, which is the basis for the Phase 4 update-safety gate.
- Route guards: `RequireSession` → `PublicOrPlayer` → `RequirePlayerReady` → `RequireOrganizer`,
  with `needs_gender` → `/welcome/gender` and `needs_onboarding` → `/onboarding` gates.

### Defects found & fixed during the work
| Defect | Fix |
|---|---|
| `Public\OpenPlayController` referenced the deleted `OpenPlaySessionResource` → 500 on `/docs-api-endpoints`, `/api/v1/public/open-play`, `RoleApiPrefixTest` | Rewrote to plain-array payloads via the shared `Contract` builders |
| SQLite `whereDate` comparison against `max()` timestamp string → ranking movement always null | Normalize with `Carbon::parse(...)->toDateString()` |
| New `Payments\PaymentListService` subdirectory not autoloaded in this Herd env | Flat `app/Services/PaymentListService.php` (matches sibling services) |
| Ranking migration created `player_location_history` (singular) vs model convention | Renamed to `player_location_histories` |
| Data-model domain map missing 20 newer tables (open-play automation/playoffs, sync, organizer, legal) | Full domain coverage added + guard test |

---

## 2. Implementation by phase

### Phase 1 — Public open play location & map
- `Contract::venueLocation()` derives address, barangay (geo chain), province, country,
  lat/lng and a Google Maps `map_url` from `tenant.venueProfile` — no duplicated columns;
  venue contacts never enter the payload.
- `Public\OpenPlayController` list/show return the venue block; drafts and
  pending/rejected sessions 404 publicly.
- `VenueCard` on the public session page: readable address, lazy Google Maps embed
  (IntersectionObserver, no API key; coordinates preferred, address fallback,
  "not configured" state), View on map / Get directions, copy-address with toast.

### Phase 2 — Public vs protected API
- Public reads (no auth, `throttle:public-api`): facilities, courts+availability, clubs,
  open-play list/detail/results/live, tournaments+brackets, rankings, legal documents,
  app-config, guest-booking flows.
- Protected: every write and every participation action (register/withdraw/join, bookings,
  payments, scoring, profile, admin).
- Open-redirect guard: `safeNext` + role-aware `destinationFor` on login (players can never
  be redirected across portal boundaries); `RequireSession` passes `state.from`.

### Phase 3 — Geographic rankings
- 5 scopes: barangay / city / province / country / **global** (all via `CompetitionView::leaderboard`).
- One ELO rating per format — scopes are *filters*, never independent ratings.
- Deterministic tie-breaks: established players first → rating → games → wins → name.
- **Movement** from daily snapshots in `player_rankings` (unique per
  user/category/scope/area/date ⇒ retry- and re-view-proof) read back a week later;
  `RankingSnapshotService::record()` runs at most once per board per day (cache-flagged).
- **Location-change policy:** `player_location_histories` records every move;
  admin-configurable cooldown `location_change_cooldown_days` (default 30, 0 = off, max 365)
  via Platform settings; message names the days remaining; boards always recompute from the
  live location; the rating itself never resets on a move.
- Privacy: `private` profiles are excluded from other viewers' boards, visible to self.

### Phase 4 — PWA branding & update
- Update gate: "Update now" drains the offline sync queue first
  (`syncEngine.syncNow("update_gate")`, 1.5 s poll / 20 s cap), progress states
  (Saving → Updating), and an explicit "Update anyway" with honest copy — SW updates never
  touch IndexedDB; pending bookings/scores stay queued.
- Branding: manifest icons/screenshots are content-hashed URLs; a branding asset change
  changes the manifest → update prompt fires → stale OS/browser icon caches bust, all with
  the stable `id: "/"` (no duplicate installs). Honest icon note in the dialog; full steps
  in `PWA.md` Phase 4.

### Phase 5 — Payments pagination & live search
- `PaymentListService`: shared server-side search (payer name/email, transaction reference,
  booking reference), status/method whitelists, `date_from`/`date_to`, sort whitelist +
  direction, `per_page` clamp (1–100), pagination meta (`current_page`, `last_page`,
  `per_page`, `total`, `from`, `to`) and a **summary (count + total_amount) computed over
  the whole filtered set**, never just the page.
- Wired into: `GET /owners/payments`, `GET /players/payment-history`,
  `GET /staff/payments/pending` (was: unbounded), `GET /organizers/{type}/{id}/payments`
  (ledger; now also `search`/`sort_by`/`sort_direction`), revenue honors `kind`.
- Frontend: `LedgerPanel` debounced search + clear, kind/period/sort controls, rows-per-page,
  `PaginationBar`, filtered-set total, empty-search state; every filter resets to page 1;
  React Query keys make stale responses impossible to override newer ones.
- **Deferred intentionally:** admin `subscriptions`/`invoices` lists (bounded dataset, stats
  need the full array, array response contract) — documented decision, not an omission.

### Phase 6 — Privacy policy & terms
- `legal_documents` (type, unique per-type version, sanitized HTML, draft/published,
  effective date, publisher) + `legal_acceptances` (user → document version, context,
  timestamp; **insert-only history**).
- `HtmlSanitizer`: allowlist sanitizer (strips script/style/iframe *with contents*, event
  handlers, `javascript:`/`data:` URLs; hardens links with `noopener noreferrer`).
- `GET /public/legal/{type}` — published version only, no auth; drafts 404.
- `AdminLegalController` — platform-admin only: list + acceptance counts, draft create
  (auto-incrementing version), edit drafts only (409 on published), publish with effective
  date, per-version acceptance history.
- Registration records exactly which versions were accepted (both register and chat
  complete flows, context `registration`); no published docs ⇒ no failure.
- Seeder ships published v1 of both documents (DPA-2012 framing, placeholder contacts) with
  an in-content **"DRAFT — pending business/legal review"** banner; added to DatabaseSeeder.

---

## 3. Database changes (all additive; rollback = standard `migrate:rollback` by batch/file)

| Migration | Tables / columns | Rollback |
|---|---|---|
| `2026_12_22_170000_add_ranking_snapshots_and_location_history` | `player_rankings` + `scope`, `area_id`, unique index; new `player_location_histories` | `down()` drops them exactly |
| `2026_12_23_100000_create_legal_documents_and_acceptances` | new `legal_documents`, `legal_acceptances` | `down()` drops them exactly |

No column was dropped, renamed, or retyped. Existing rows are untouched (legacy
`player_rankings` rows keep `scope = NULL`; the new unique index tolerates them).

## 4. New/changed API surface

| Endpoint | Auth | Change |
|---|---|---|
| `GET /public/open-play`, `GET /public/open-play/{session}` | none | now works (was 500); venue block; drafts/pending/rejected hidden |
| `GET /public/legal/{type}` | none | new |
| `GET /admin/legal`, `POST /admin/legal`, `GET/PATCH /admin/legal/{doc}`, `POST /admin/legal/{doc}/publish`, `GET /admin/legal/{doc}/acceptances` | platform admin | new |
| `PATCH /account/gender` | any non-admin | new (one-time gender gate) |
| `GET /rankings?scope=global` | optional | global scope now served (was 409) |
| `GET /rankings` payload | optional | + `movement` per entry |
| `GET /owners/payments`, `GET /players/payment-history`, `GET /staff/payments/pending`, `GET /organizers/{type}/{id}/payments` | role | + `search`, `payment_method`, `date_from/to`, `sort_by/direction`; full pagination meta + filtered-set `summary` |
| `PATCH /player/location` | player | + cooldown policy (422 with days remaining) |
| Platform settings | platform admin | + `location_change_cooldown_days` (0–365) |

## 5. Test results

- **Backend (Pest):** 919 passed / 9,119 assertions; **7 failures, all pre-existing from the
  separate in-flight open-play refactor** (deleted `OpenPlaySessionResource` →
  Workflow/MatchesSummary/detail docs; FairnessCalculator float; court-photo rule; staff
  Google-link; sysadmin web panel; ProductionAppUrl env) — none introduced by this work.
  New suites: `PaymentsListTest` (10), `GeographicRankingsTest` (9),
  `PublicOpenPlayLocationTest` (8), `DataModelDocsTest` (3), `LegalDocumentsTest` (9) — all green.
- **Frontend:** `pnpm typecheck` clean across all 7 projects; eslint clean on every touched
  file; Prettier clean; player tests 7/7; portal suite shows only the same 4 pre-existing
  failures (`owner-signup-rules`, `open-play-rules` check-in) as before this work;
  production builds pass in all apps.
- **Live checks:** public open-play venue payload (with cleanup), global rankings endpoint,
  legal documents endpoint — all 200 with expected payloads against the running dev server.

## 6. Deployment instructions

**Backend**
1. `composer install --no-dev` (new service files are PSR-4; run `composer dump-autoload` if
   opcache/classmap caches are in play).
2. `php artisan migrate --force` (both new migrations are additive).
3. `php artisan db:seed --class=LegalDocumentsSeeder --force` — ships placeholder legal v1;
   **replace content via the admin Legal screen after legal review**.
4. Ensure `DATA_MODEL_DOCS_ENABLED` stays off in production unless the schema portal should
   be reachable there.

**Frontend (`CourtFlex`)**
1. `pnpm install && pnpm build` (all apps).
2. Deploy `apps/player/dist` as the PWA origin with the cache rules in `PWA.md` §G
   (worker + manifest `no-store`; hashed assets immutable).
3. For a **branding release**: run `scripts/generate-app-icons.py`, `pnpm pwa:assets`
   (if present), then `pnpm build` — hashed icon URLs and SW revisions update automatically.

## 7. Rollback

- **Code:** `git revert` the pass commits (or `git checkout <previous-tag>`); the frontend is
  a static bundle — redeploy the previous `dist`.
- **DB:** `php artisan migrate:rollback --step=2` (drops legal tables) then
  `php artisan migrate:rollback --step=1` targeting
  `2026_12_22_170000_add_ranking_snapshots_and_location_history` (drops ranking columns +
  location histories). No data in these tables is source-of-truth; rollback loses only
  snapshots/history, never bookings, payments or ratings.
- **Emergency PWA kill switch:** `PWA_DISABLED=true pnpm build` ships a self-unregistering
  worker (pre-existing mechanism, unchanged).

## 8. Known limitations & outstanding issues

1. Seven pre-existing backend failures and four pre-existing portal failures stem from the
   separate open-play refactor (deleted `OpenPlaySessionResource` and related) — owned by
   that workstream, not this one.
2. Legal content is placeholder and **must be reviewed by the business owner or counsel**
   before official publication; the admin Legal screen is the replacement path.
3. Admin billing `subscriptions`/`invoices` lists intentionally keep in-memory filtering
   (bounded dataset, stats depend on the full array).
4. iOS Safari cannot refresh launcher icons without remove/re-add; the update dialog says so.
5. `Sort by` on the payments ledger is a selector, not per-column click sorting (DataTable
   has no sort support); acceptable for the current data volume.
6. Global leaderboards mix countries by design; per-country views remain available.
7. Web Push remains deferred (pre-existing decision, PWA.md §M).
