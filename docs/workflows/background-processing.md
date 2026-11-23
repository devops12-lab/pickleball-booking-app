---
title: Background jobs, events and notifications
category: Background jobs & notifications
status: Partially Implemented
order: 10
summary: The queue, cache and session infrastructure, subscription lifecycle scheduled commands, and the jobs, events, mail and notifications that do not exist yet.
sources:
  - database/migrations/0001_01_01_000001_create_cache_table.php
  - database/migrations/0001_01_01_000002_create_jobs_table.php
  - routes/console.php
  - app/Console/Commands/GenerateRenewalInvoicesCommand.php
  - app/Console/Commands/ProcessExpiredSubscriptionsCommand.php
  - app/Console/Commands/ProcessPendingDowngradesCommand.php
---

# Background jobs, events and notifications

## What exists

- The `jobs`, `job_batches` and `failed_jobs` tables, and `.env.example` sets `QUEUE_CONNECTION=database`.
- The `cache` and `cache_locks` tables for the database cache store, and the `sessions` table for database sessions.
- One scheduled task in `routes/console.php`: `sanctum:prune-expired --hours=24` runs daily. Because `sanctum.expiration` is not set, it only removes tokens that were given their own `expires_at`; normal login tokens never expire and are not pruned. The scheduler only runs if `php artisan schedule:run` is triggered by cron or `schedule:work`.

### Subscription scheduled commands

Three Artisan commands handle subscription lifecycle processing:

| Command | Description | Error handling |
| --- | --- | --- |
| `subscriptions:generate-renewals` | Creates renewal invoices (sequential `INV-YYYYMMDD-NNNN` format) for subscriptions ending within 7 days. Each invoice is created inside a `DB::transaction`. | Per-record try/catch with `Log::error`; one failure does not halt others. |
| `subscriptions:process-expiration` | Moves `past_due` subscriptions to `expired` after a 7-day grace period, and expires `cancelled` subscriptions past their period end. | Outer try/catch with `Log::error`. |
| `subscriptions:process-downgrades` | Applies pending plan or billing interval changes at the end of the billing period. Subscription and tenant updates are wrapped in `DB::transaction`. | Per-record try/catch with `Log::error`; one failure does not halt others. |

## What does not exist

| Building block | State |
| --- | --- |
| Jobs (`app/Jobs`) | None. Nothing is dispatched to the queue. |
| Events and listeners (`app/Events`, `app/Listeners`) | None. No `event()` calls. |
| Notifications (`app/Notifications`) | None, and there is no `notifications` table. |
| Mail | No `Mail::` calls anywhere. |

Every operation in the backend runs synchronously inside the HTTP request.

## Consequences for workflows

- Password reset tokens are stored but never sent (see [Authentication](authentication.md)).
- Booking confirmations, payment results and club approvals produce no messages to players.
- There is no reservation-hold expiry: pending bookings stay pending until staff or the player change them.

The roadmap (`docs/IMPLEMENTATION_ROADMAP.md`) plans e-receipts, reservation holds, waitlists and subscription billing, all of which would need queued jobs or scheduled commands.
