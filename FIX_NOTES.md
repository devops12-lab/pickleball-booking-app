# Fix for 500 Internal Server Error on /api/v1/open-play/{session}/dashboard

## Issue
Frontend CourtFlex apps were getting 500 Internal Server Errors when calling `GET http://127.0.0.1:5174/api/v1/open-play/4/dashboard`.

## Root Cause
The Vite development server proxy was only configured for `/api` prefix, but the frontend API calls use `/api/v1` prefix. Requests to `/api/v1/...` bypassed the proxy and hit the Vite dev server on port 5174, which doesn't have the API routes, resulting in 500 errors.

## Fix
Added `/api/v1` proxy rule to Vite dev server configuration in all frontend apps:

### `apps/player/vite.config.ts`
- Added `/api/v1`: { target: "http://127.0.0.1:8000" } to both `server.proxy` and `preview.proxy`

### `apps/admin/vite.config.ts`
- Added `/api/v1`: { target: "http://127.0.0.1:8000" } to `proxy` section

### `apps/portal/vite.config.ts`
- Added `/api/v1`: { target: "http://127.0.0.1:8000" } to `proxy` section

## Verification
To verify the fix works:
1. Start Laravel backend: `php artisan serve` (port 8000)
2. Start Vite dev server: `pnpm dev` (port 5174)
3. Make the API call and confirm it reaches the Laravel backend instead of returning 500

The dashboard endpoint `GET /api/v1/open-play/{session}/dashboard` in `OpenPlaySessionController@dashboard` will now properly receive the request and can authorize/return data.