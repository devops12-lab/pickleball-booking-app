---
title: Platform administration
category: Platform administration
status: Partially Implemented
order: 10
summary: What system admins can do — manage tenants, subscription plans, analytics, audit logs and settings — and how tenant status affects facility access.
sources:
  - routes/api/v1/admin.php
  - app/Http/Controllers/Api/V1/Admin/TenantController.php
  - app/Http/Controllers/Api/V1/Admin/SubscriptionController.php
  - app/Http/Controllers/Api/V1/Admin/AnalyticsController.php
  - app/Http/Controllers/Api/V1/Admin/DashboardController.php
  - app/Http/Controllers/Api/V1/Admin/PlatformPaymentMethodController.php
  - app/Http/Controllers/Api/V1/Admin/AdminSettingsController.php
  - app/Http/Controllers/Api/V1/Compat/AdminUserController.php
  - app/Http/Controllers/Api/V1/Compat/AdminOrgController.php
  - app/Http/Controllers/Api/V1/Compat/AdminBillingController.php
  - app/Http/Controllers/Api/V1/Compat/AdminRatingController.php
  - app/Http/Requests/Admin/StoreTenantRequest.php
  - app/Http/Requests/Admin/UpdateTenantStatusRequest.php
  - app/Http/Requests/Admin/StoreSubscriptionPlanRequest.php
  - app/Http/Middleware/IdentifyTenant.php
  - app/Models/Tenant.php
  - app/Models/PlatformPaymentMethod.php
---

# Platform administration

All admin business routes use `auth:sanctum`, `account.active`, `role:system-admin` and `throttle:api`. These routes are hidden from the public API reference outside the local environment.

## Capabilities

| Endpoint | What it does |
| --- | --- |
| `GET /admin/dashboard` | Counts tenants, active tenants, users and bookings; sums verified payment amounts; shows the 5 latest audit logs. |
| `GET /admin/tenants` | Paginated tenants, filterable by `status` and a name `search`. |
| `POST /admin/tenants` | Creates a tenant (slug generated, default status `active`). No owner membership is created. |
| `GET /admin/tenants/{tenant}` | Tenant with facilities and subscription. |
| `PATCH /admin/tenants/{tenant}/status` | Sets `active`, `suspended` or `trial`. |
| `GET /admin/subscriptions` | All plans with subscription counts, plus the 20 most recent tenant subscriptions. |
| `POST /admin/subscription-plans` | Creates a plan with a generated slug. |
| `GET /admin/analytics` | User growth per day. |
| `GET /admin/audit-logs` | Paginated audit logs with the acting user. |
| `GET /admin/settings` | All rows of `platform_settings`. |
| `GET /admin/payment-methods` | List platform payment methods for subscription billing. |
| `POST /admin/payment-methods` | Create a platform payment method (cash, gcash, maya, qrph, bank_transfer, other). |
| `PATCH /admin/payment-methods/{id}` | Update a platform payment method. |
| `DELETE /admin/payment-methods/{id}` | Delete a platform payment method. |

### Pagination

The SPA compatibility admin endpoints (`/admin/users`, `/admin/venues`, `/admin/clubs`, `/admin/subscriptions`, `/admin/invoices`, `/admin/ratings`) return paginated responses. All accept `per_page` (default 25) and standard page parameters. Filtering is performed at the SQL level with `WHERE`/`whereHas` clauses instead of loading all rows into memory.

## Tenant status and facility access

```mermaid
flowchart LR
    A[Admin sets tenant status] --> B{status}
    B -- active --> C[Owner and staff requests pass IdentifyTenant]
    B -- suspended --> D[403 facility account is inactive or suspended]
    B -- trial --> D
```

`Tenant::isActive()` is true only for `active`. **A tenant on `trial` is treated as suspended**, so its owners and staff are locked out of their business routes. Public discovery endpoints do not check tenant status.

## Not implemented

- Online payment gateway integration (GCash, Maya, Stripe webhooks) — invoices are manually marked as paid by admins.
- Automated email notifications when invoices are issued or subscriptions expire.
