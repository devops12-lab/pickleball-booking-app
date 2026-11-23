# Application Roles & Responsibilities

This document describes each role in the **CourtFlex (Pickleball Booking App)** backend, its purpose, scope, authentication rules, assigned permissions, and concrete tasks based on the current codebase (`RolesAndPermissionsSeeder`, role-scoped API routes, middleware, and services).

---

## Roles Overview

| Role | Slug | Scope | Primary Purpose | API Portal Prefix |
| :--- | :--- | :--- | :--- | :--- |
| **System Administrator** | `system_admin` | Platform | Platform-wide governance, tenant/club approvals, billing & subscriptions, ratings/disputes, analytics, ads, settings, and database backups. | `/api/v1/admin/*` |
| **Facility Owner** | `owner` | Tenant | Full operational and commercial management of their venue/tenant: facilities, courts, staff, bookings, payments, storefront, subscriptions, and ad requests. | `/api/v1/owners/*` |
| **Facility Staff** | `staff` | Tenant | Day-to-day front-desk and court operations: managing bookings, checking in players, handling walk-in guest bookings, and verifying customer payments. | `/api/v1/staff/*` |
| **Player** | `player` | Platform (Global) | Baseline role for every active registered user: discovering venues, booking courts, paying/uploading proof, joining clubs/open play, competing in tournaments, and tracking rankings. | `/api/v1/players/*` |
| **Club Manager / Organizer** | `club_manager` | Tenant / Delegated Club | Managing clubs, member rosters/approvals, organizing tournaments, submitting match scores, and submitting club advertisement requests. | `/api/v1/organizers/*` |
| **Public / Guest Visitor** | `—` *(Unauthenticated)* | Public (No Account) | Unauthenticated discovery of venues, courts, availability, clubs, open play, tournaments, live matches, rankings, and email-verified guest bookings. | `/api/v1/public/*` *(+ public `/api/v1/*`)* |

> **Additional Non-RBAC Actors:**
> - **Club Membership Roles (`club_members.role`)**: `manager`, `organizer`, and `member` (scoped to an individual club).

---

## 1. System Administrator (`system_admin`)

- **Scope:** Platform-wide (bypasses tenant membership checks; `hasPermission()` always returns `true`).
- **Authentication:** Email and password only (`/api/v1/admin/auth/*`). Google OAuth login and self-registration are disabled.
- **Purpose:** Governs the entire multi-tenant platform, oversees compliance, billing, competition integrity, platform configuration, and disaster recovery.

### Key Tasks & Responsibilities
- **Tenant & Venue Governance:** Create, list, inspect, approve/decide on venues, and activate/suspend tenants (`/admin/tenants`, `/admin/venues`).
- **User Administration:** View all platform users, update account statuses (suspend/activate), and trigger password resets (`/admin/users`).
- **Club Administration:** Review/decide on clubs and create, update, or delete clubs (`/admin/clubs`).
- **Subscription Plans, Billing & Revenue:** Create/update/delete subscription plans, inspect subscriptions, extend trials, change plans, manage invoices (mark paid / void), and monitor platform revenue (`/admin/plans`, `/admin/subscription-plans`, `/admin/subscriptions`, `/admin/invoices`, `/admin/revenue`).
- **Competition & Rating Governance:** Review disputed match results, resolve or reverse match outcomes, inspect/manually adjust player ratings, and configure ELO rating rules (`/admin/disputes`, `/admin/matches/{match}/resolve|reverse`, `/admin/ratings`, `/admin/rating-rules`).
- **Platform & CEO Analytics:** Access executive and operational analytics across overview, users, facilities, bookings, revenue, subscriptions, clubs, tournaments, and advertisements (`/admin/analytics/*`).
- **Advertisements Management:** Create, update, delete, publish, pause, and review owner/organizer advertisement requests (`/admin/advertisements/*`).
- **Platform Configuration & Communications:** View audit logs, manage global announcements, update platform/email/app/social settings, and send test emails (`/admin/audit-logs`, `/admin/announcements`, `/admin/settings*`, `/admin/email-settings`).
- **Database Backup & Restore:** Create, upload, download, inspect, delete, and restore database backups, monitor backup operations/audit logs, and configure/run backup schedules (`/admin/database-backups/*`, `/admin/backup-schedules/*`).

### Seeded Permissions
All seeded permissions (full platform access).

---

## 2. Facility Owner (`owner`)

- **Scope:** Tenant-scoped (`tenant.context` + `tenant.access` + `role:owner`).
- **Authentication:** Email/password registration & login, Google OAuth, email verification, and password reset (`/api/v1/owners/auth/*`).
- **Purpose:** Operates and monetizes one or more pickleball venues/facilities within their tenant, including staffing, pricing, storefront branding, and SaaS subscription management.

### Key Tasks & Responsibilities
- **Dashboard & Reporting:** View tenant dashboard metrics and operational/financial reports (`/owners/dashboard`, `/owners/reports`).
- **Facility Management:** Create, view, update, and delete facilities belonging to their tenant (`/owners/facilities`).
- **Court & Gallery Management:** Create, view, update, and delete courts; upload, reorder, and remove court gallery images (1–5 per court); configure operating hours, price rules, and court exceptions (`/owners/courts*`, compat `/clubs/{club}/courts*`).
- **Staff Management:** Create/invite staff accounts, view/update staff profiles, toggle staff status, reset/update staff credentials, and remove staff (`/owners/staff`).
- **Bookings & Walk-In Guest Bookings:** View all facility bookings and create, view, or cancel walk-in guest bookings (`/owners/bookings`, `/owners/guest-bookings`).
- **Payments & Payment Methods:** View facility payments, verify customer payments, and manage accepted checkout payment channels (`payment_methods.manage`) (`/owners/payments`, `/owners/payment-methods`).
- **Court Front / Storefront Branding:** Manage the public facility storefront profile, logo, cover image (`court_front.manage`), and storefront social links (`/owners/court-front`, `/owners/storefront/social-links`).
- **Tenant Subscription Management:** View current subscription, subscribe, change billing interval, upgrade/downgrade, cancel, view invoices, and monitor plan usage (`/owners/subscription/*`).
- **Advertisements:** Submit and track advertisement requests and view active ads (`/owners/advertisement-requests`, `/owners/advertisements`).
- **Organizer Access:** Also permitted on `/api/v1/organizers/*` routes to manage clubs and tournaments.

### Seeded Permissions
- **Tenants:** `tenants.view`, `tenants.update`
- **Staff:** `staff.manage`, `staff.view`
- **Facilities & Courts:** `facilities.manage`, `facilities.view`, `courts.create`, `courts.update`, `courts.delete`, `courts.view`
- **Bookings:** `bookings.create`, `bookings.view`, `bookings.manage`, `bookings.cancel`
- **Payments & Methods:** `payments.view`, `payments.verify`, `payments.refund`, `payment_methods.manage`
- **Storefront:** `court_front.manage`
- **Clubs, Open Play & Tournaments:** `clubs.create`, `clubs.manage`, `clubs.view`, `open_play.create`, `open_play.manage`, `tournaments.create`, `tournaments.manage`
- **Matches & Audit:** `scores.submit`, `scores.verify`, `audit_logs.view`

---

## 3. Facility Staff (`staff`)

- **Scope:** Tenant-scoped (`tenant.context` + `tenant.access` + `role:staff`).
- **Authentication:** Invitation acceptance (`/api/v1/staff/auth/accept-invitation`), email/password login, Google OAuth, and password reset.
- **Purpose:** Handles front-desk and on-site venue operations without administrative access to facility configuration, billing, or staff management.

### Key Tasks & Responsibilities
- **Operations Dashboard:** View daily operational metrics and schedules (`/staff/dashboard`).
- **Booking Facilitation:** View tenant bookings and update booking statuses (`/staff/bookings`, `/staff/bookings/{booking}/status`).
- **Player Check-In:** Check players in for confirmed court bookings (`/staff/bookings/{booking}/check-in`).
- **Walk-In Guest Bookings:** List, create, inspect, and cancel walk-in guest bookings at the front desk (`/staff/guest-bookings`).
- **Payment Verification:** View pending payments and verify submitted payment receipts (`/staff/payments/pending`, `/staff/payments/{payment}/verify`).
- **Advertisements:** View relevant advertisements (`/staff/advertisements`).
- **Open Play & Match Support (Permission-Scoped):** Seeded with permissions to manage open play sessions and submit/verify match scores.

### Seeded Permissions
- **Courts:** `courts.view`
- **Bookings:** `bookings.view`, `bookings.manage`
- **Payments:** `payments.view`, `payments.verify`
- **Open Play & Matches:** `open_play.manage`, `scores.submit`, `scores.verify`

---

## 4. Player (`player`)

- **Scope:** Platform / Global. Every active registered user automatically holds baseline `player` capabilities (`User::hasRole('player')` returns `true` for any active user).
- **Authentication:** Self-registration, email verification, email/password login, Google OAuth, and password reset (`/api/v1/players/auth/*`).
- **Purpose:** End-user consumer role for discovering pickleball venues, booking courts, participating in community play/tournaments, and tracking competitive progress.

### Key Tasks & Responsibilities
- **Dashboard & Profile:** View personal dashboard, manage player profile details, location, and avatar (`/players/dashboard`, `/players/profile*`).
- **Court Bookings:** Create, list, view, and cancel their own court bookings (`/players/bookings`).
- **Payments:** View accepted payment methods for a facility, upload payment proof/receipts, and view personal payment history (`/players/tenants/{tenant}/payment-methods`, `/players/payments/{payment}/proof`, `/players/payment-history`).
- **Clubs:** Browse available clubs, view joined clubs, join clubs, and leave clubs (`/players/clubs*`).
- **Open Play:** Browse and join open play sessions (`/players/open-play*`).
- **Tournaments:** Browse and register for tournaments (`/players/tournaments*`).
- **Rankings & Statistics:** View player rankings, personal match history, and performance statistics (`/players/rankings`, `/players/statistics`, compat `/player/matches`).
- **Advertisements & Notifications:** View player-targeted ads and manage notifications/preferences (`/players/advertisements`, compat `/notifications*`).

### Seeded Permissions
- **Facilities & Courts:** `facilities.view`, `courts.view`
- **Bookings:** `bookings.create`, `bookings.view`, `bookings.cancel`
- **Clubs:** `clubs.view`, `clubs.join`
- **Open Play & Tournaments:** `open_play.join`, `tournaments.participate`

---

## 5. Club Manager / Organizer (`club_manager`)

- **Scope:** Tenant / Delegated Club (`role:club_manager,owner,system_admin` on `/api/v1/organizers/*`).
- **Authentication:** Assignment acceptance (`/api/v1/organizers/auth/accept-assignment`), email/password login, Google OAuth, and password reset.
- **Purpose:** Organizes community clubs, manages member rosters, runs tournaments, and records official match results.

### Key Tasks & Responsibilities
- **Organizer Dashboard:** View club and tournament overview metrics (`/organizers/dashboard`).
- **Club Management:** Create, list, inspect, update, and delete clubs (deletion requires club creator or system admin) (`/organizers/clubs`).
- **Member Management:** View club member rosters and approve pending membership requests (`/organizers/clubs/{club}/members`, `/organizers/clubs/{club}/members/{player}/approve`); in compat APIs, also manage membership plans, dues, and club revenue/payments.
- **Tournament Management:** Create, list, view, update, and delete tournaments they organize (`/organizers/tournaments`).
- **Match Scoring:** Submit official match scores/results for tournament matches (`/organizers/tournaments/{tournament}/matches/{match}/results`).
- **Advertisements:** Submit and track advertisement requests and view active ads (`/organizers/advertisement-requests`, `/organizers/advertisements`).

### Seeded Permissions
- **Clubs:** `clubs.manage`
- **Tournaments:** `tournaments.create`, `tournaments.manage`
- **Matches:** `scores.submit`

---

## Secondary & Unauthenticated Actors

### Club Membership Roles (`club_members.role`)
Within a specific club, members hold one of three club-level roles:
- **`manager`**: Club leadership role; can update club settings and manage/approve club members (alongside the club creator).
- **`organizer`**: Delegated club organizer; can manage club activities, rosters, and sessions.
- **`member`**: Standard club member; can view private club details and participate in club activities.

### Public API Access (Unauthenticated / Guest Visitor)

- **Scope:** Public / Platform-wide (no account or Bearer token required).
- **Authentication:** None for discovery endpoints. Guest court bookings require an email-delivered verification code to confirm ownership.
- **Rate Limiting:**
  - Canonical public routes (`/api/v1/public/*`): `throttle:public-api` (60 requests/minute per IP).
  - Guest booking verification code (`/api/v1/public/guest-bookings/code`): `throttle:email-verification` (5 requests/minute per IP).
  - Guest booking creation (`/api/v1/public/guest-bookings`): `throttle:resource-creation` (10 requests/minute unauthenticated per IP).
- **Purpose:** Allows prospective players and visitors to discover pickleball venues, inspect real-time court availability and pricing, follow community competitions/rankings/live matches, and book courts as a guest without creating an account.

#### Canonical Public API (`/api/v1/public/*`)
- **App Configuration:** `GET /api/v1/public/app-config` — Fetch public application configuration.
- **Facilities & Storefronts:** `GET /api/v1/public/facilities`, `GET /api/v1/public/facilities/{facility}`, `GET /api/v1/public/tenants/{tenant}/court-front` — Browse facilities and view public facility storefronts (logo, cover image, opening copy).
- **Courts & Availability:** `GET /api/v1/public/courts`, `GET /api/v1/public/courts/{court}`, `GET /api/v1/public/courts/{court}/availability` — Browse courts and check real-time slot availability.
- **Clubs:** `GET /api/v1/public/clubs`, `GET /api/v1/public/clubs/{club}` — Browse public club listings and club details.
- **Open Play:** `GET /api/v1/public/open-play`, `GET /api/v1/public/open-play/{session}`, `GET /api/v1/public/open-play/{session}/results` — Browse open play sessions and view session results.
- **Tournaments & Rankings:** `GET /api/v1/public/tournaments`, `GET /api/v1/public/tournaments/{tournament}`, `GET /api/v1/public/tournaments/{tournament}/results`, `GET /api/v1/public/rankings` — Browse tournaments, tournament results, and player rankings.
- **Guest Court Bookings:**
  - `POST /api/v1/public/guest-bookings/code` — Request an email verification code.
  - `POST /api/v1/public/guest-bookings` — Create an email-verified guest court booking.
  - `POST /api/v1/public/guest-bookings/find` — Look up an existing guest booking.
  - `POST /api/v1/public/guest-bookings/cancel` — Cancel an existing guest booking.

#### Public SPA Compatibility API (`/api/v1/*`)
- **Platform & Announcements:** `GET /api/v1/platform/settings`, `GET /api/v1/announcements` — Public platform settings and announcements.
- **Discovery, Venues & Quotes:** `GET /api/v1/geo/{level}`, `GET /api/v1/discovery/amenities`, `GET /api/v1/discovery/courts`, `GET /api/v1/courts/{court}`, `GET /api/v1/courts/{court}/availability`, `GET /api/v1/venues/{slug}/booking-day`, `GET /api/v1/bookings/quote` — Geographic lookups, court/amenity discovery, daily venue schedules, and booking price quotes.
- **Open Play, Tournaments, Live Matches & Rankings:** `GET /api/v1/open-play`, `GET /api/v1/open-play/{session}`, `GET /api/v1/organizers/{type}/{id}/sessions`, `GET /api/v1/tournaments`, `GET /api/v1/tournaments/{tournament}`, `GET /api/v1/matches/{match}`, `GET /api/v1/matches/{match}/events`, `GET /api/v1/rankings`, `GET /api/v1/rankings/areas` — Browse community play, watch live match details/point history, and view regional rankings.
- **Guest Bookings (Compat):** `POST /api/v1/guest/code`, `POST /api/v1/guest/bookings`, `POST /api/v1/guest/booking`, `POST /api/v1/guest/booking/receipt`, `POST /api/v1/guest/booking/cancel` — Email-verified guest booking lifecycle including receipt requests.
- **Public Auth & Onboarding Entry Points:** Unauthenticated login, registration, owner signup, invitation/assignment acceptance, and password reset endpoints under `/api/v1/auth/*`, `/api/v1/owner-signup*`, and `/api/v1/{admin|owners|staff|players|organizers}/auth/*`.

#### Access Boundaries
- Read-only across all discovery resources; joining clubs, joining open play sessions, registering for tournaments, uploading payment proofs, and submitting/verifying match scores require an authenticated account.

---

## Multi-Role & Authorization Notes

1. **Contextual Multi-Role Support:** A single user account can hold different roles in different tenants (e.g., `owner` of Tenant A, `staff` at Tenant B, and globally a `player`).
2. **Per-User Permission Overrides:** The `user_permissions` table supports granting or revoking specific permissions per user (globally or per tenant), taking precedence over role permissions.
3. **Current Enforcement Details:**
   - Most routes enforce access via `role:` middleware (`EnsureRole`) plus controller-level ownership/tenant checks.
   - Fine-grained `permission:` middleware (`RequirePermission`) is actively applied on database backup routes (`database_backups.*`), owner payment methods (`payment_methods.manage`), and owner storefront routes (`court_front.manage`).
   - **Known Login vs. Route Differences:**
     - `RoleAuthenticationService` allows `owner` users to authenticate into the staff portal, but `/api/v1/staff/*` routes enforce `role:staff` (owners without an explicit `staff` role receive `403`).
     - Club-only `manager`/`organizer` members without a `club_manager`, `owner`, or `system_admin` tenant role can authenticate into the organizer portal, but `/api/v1/organizers/*` routes enforce `role:club_manager,owner,system_admin`.
