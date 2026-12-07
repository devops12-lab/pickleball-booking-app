# SMTP Failover Guide (Mailtrap + Mailjet)

CourtFlex uses an automatic two-provider SMTP failover pipeline built on Laravel 13's `failover` mailer and `App\Services\Mail\ResilientFailoverTransport`:

- **Primary SMTP:** Mailtrap (`live.smtp.mailtrap.io:587`, STARTTLS required)
- **Secondary SMTP:** Mailjet (`in-v3.mailjet.com:587`, STARTTLS required)
- **Default From Address:** `support@courtflex.online`

All Laravel Mailables (`CourtFlexMail`), Notifications (`DatabaseBackupNotification`), Password Resets, and queued transactional jobs (`SendTransactionalEmailJob`) automatically route through this failover transport when `MAIL_MAILER=failover`.

> **Note on Admin Portal SMTP Override:** If a Super Admin explicitly enables custom SMTP settings in `PlatformSetting` (`mail_enabled = true`), `EmailSettingsService` honors that database override for `CourtFlexMail`. When database SMTP is disabled (default), `EmailSettingsService` automatically uses the environment `failover` mailer.

---

## 1. Architecture & Error Handling

### What Laravel's Native Failover Handles vs. Custom Logic

| Capability | Laravel Native `FailoverTransport` | CourtFlex `ResilientFailoverTransport` |
| :--- | :---: | :---: |
| Switch provider on SMTP transport exception | Yes | Yes |
| Configurable provider order via env | Manual | Yes (`MAIL_FAILOVER_ORDER`) |
| Pre-flight credential & port validation | No | Yes (`MailProviderConfigValidator`) |
| Classify auth / connection / quota / recipient errors | No | Yes (`SmtpErrorClassifier`) |
| Redact credentials/AUTH strings from failure logs | No | Yes |
| Cache-backed cooldown on quota or repeated failures | In-memory only (per process) | Shared cache across workers (`MailProviderHealthMonitor`) |
| Prevent duplicate sends on ambiguous post-DATA timeout | No | Yes (halts failover & marks `ambiguous`) |
| Per-attempt DB audit log (`email_delivery_logs`) | No | Yes (`MailDeliveryLogger`) |
| Proactive provider credit balance polling | No | Not polled automatically (see Known Limitations) |

### Health Cooldown Policy
- **Quota / sending-limit rejections** (e.g. SMTP `550`/`452` with quota/limit/credit text): immediately puts the provider into cooldown for `MAIL_FAILOVER_QUOTA_COOLDOWN_SECONDS` (default `900s` / 15 minutes).
- **Connection / authentication failures**: increments a consecutive failure counter; enters cooldown for `MAIL_FAILOVER_COOLDOWN_SECONDS` (default `180s` / 3 minutes) after `MAIL_FAILOVER_FAILURE_THRESHOLD` (default `3`) consecutive failures.
- **Single transient transport or recipient errors** (e.g., `550 User unknown`): do **not** trip the provider circuit breaker.
- **Graceful degradation:** If *all* providers are in cooldown, the transport still attempts them in configured priority order rather than dropping mail.

---

## 2. Mailtrap Setup (Primary SMTP)

1. Create an account at [https://mailtrap.io](https://mailtrap.io).
2. In the left sidebar, open **Sending Domains** (Email Sending — *not* Email Testing/Sandbox).
3. Click **Add Domain**, enter `courtflex.online`, and complete the DNS verification records (see Section 4).
4. Once the domain status shows **Verified**, open **Sending Domains → `courtflex.online` → Integration → SMTP**.
5. Copy the credentials into your `.env` (or `.env.docker`):
   ```dotenv
   MAILTRAP_HOST=live.smtp.mailtrap.io
   MAILTRAP_PORT=587
   MAILTRAP_USERNAME=api
   MAILTRAP_PASSWORD=<your-mailtrap-smtp-token>
   ```

---

## 3. Mailjet Setup (Secondary SMTP)

1. Create an account at [https://www.mailjet.com](https://www.mailjet.com).
2. Go to **Account Settings → Senders & Domains → Add a Sending Domain** and add `courtflex.online`.
3. Complete the ownership check and copy Mailjet's SPF and DKIM DNS records (see Section 4).
4. Go to **Account Settings → REST API → API Key Management** (or **SMTP and SEND API Settings**).
5. Copy the **API Key** (SMTP username) and **Secret Key** (SMTP password) into `.env` (or `.env.docker`):
   ```dotenv
   MAILJET_HOST=in-v3.mailjet.com
   MAILJET_PORT=587
   MAILJET_USERNAME=<your-mailjet-api-key>
   MAILJET_PASSWORD=<your-mailjet-secret-key>
   ```

---

## 4. Domain Verification, SPF, DKIM, DMARC & Cloudflare DNS

> **CRITICAL — Preserve Hostinger Incoming Email:**
> If `courtflex.online` receives email on **Hostinger**, **DO NOT delete or modify your existing Hostinger `MX` records** (`mx1.hostinger.com`, `mx2.hostinger.com`). Both Mailtrap and Mailjet are *outbound-only* SMTP relays and do **not** require changing `MX` records.

In **Cloudflare Dashboard → `courtflex.online` → DNS → Records**, ensure every mail-related record is **DNS Only (gray cloud)** — never proxied (orange cloud).

### A. Preserve Existing Hostinger MX Records
Keep your existing Hostinger MX records untouched:

| Type | Name | Mail Server | Priority | Proxy Status |
| :--- | :--- | :--- | :--- | :--- |
| `MX` | `@` | `mx1.hostinger.com` | `5` | DNS Only |
| `MX` | `@` | `mx2.hostinger.com` | `10` | DNS Only |

### B. Combined SPF Record (Must Have Only ONE `v=spf1` TXT Record)
DNS allows **only one** SPF `TXT` record per domain. Merge Hostinger, Mailtrap, and Mailjet into a single `TXT` record at `@`:

| Type | Name | Content |
| :--- | :--- | :--- |
| `TXT` | `@` | `v=spf1 include:_spf.mail.hostinger.com include:_spf.mailtrap.live include:spf.mailjet.com ~all` |

*(Always verify the exact `include:` hostname shown in your Mailtrap and Mailjet dashboards, as Mailtrap uses a domain-specific `CNAME` return-path record on newer setups.)*

### C. DKIM Records (Separate Selectors — No Conflict)
Add the exact `CNAME` or `TXT` DKIM records provided by each dashboard:
- **Mailtrap:** Typically 2 `CNAME` records (`mt1._domainkey`, `mt2._domainkey`) plus a `CNAME` for DMARC/return-path (`mailtrap` / `bounces`). Set Proxy Status to **DNS Only**.
- **Mailjet:** 1 `TXT` record (`mailjet._domainkey`) containing `k=rsa; p=...`.
- **Hostinger:** Keep any existing Hostinger DKIM records (`hostingermail-a._domainkey`, etc.) untouched.

### D. DMARC Record
Add one `_dmarc` `TXT` record (start with `p=none` while monitoring, then tighten to `p=quarantine` or `p=reject` after verifying alignment):

| Type | Name | Content |
| :--- | :--- | :--- |
| `TXT` | `_dmarc` | `v=DMARC1; p=quarantine; rua=mailto:dmarc@courtflex.online; pct=100; adkim=r; aspf=r` |

---

## 5. Changing the Primary SMTP Provider

Provider order is controlled solely through `.env` / `.env.docker` — no code changes required:

```dotenv
# Default: Mailtrap primary, Mailjet secondary
MAIL_FAILOVER_ORDER=mailtrap,mailjet

# Swap to Mailjet primary, Mailtrap secondary
MAIL_FAILOVER_ORDER=mailjet,mailtrap
```

After changing `.env` / `.env.docker`:
1. Refresh cached configuration: `php artisan config:cache` (or `php artisan optimize`).
2. Restart queue workers so long-running PHP processes load the new configuration (see Section 8).

---

## 6. Testing Automatic Failover

### Check Configuration & Health Status
```bash
php artisan mail:failover-status
```

### Reset Cached Cooldowns
```bash
php artisan mail:failover-status --reset
```

### Live End-to-End Failover Drill (Staging / Maintenance Window)
1. Temporarily set an invalid `MAILTRAP_PASSWORD` in staging `.env` and run `php artisan config:clear`.
2. Send a test email:
   ```bash
   php artisan mail:failover-status --test=your-inbox@example.com
   ```
3. Verify the email arrives in your inbox and check `email_delivery_logs`:
   - Attempt `1`: `provider = mailtrap`, `status = failed`, `failure_category = authentication`
   - Attempt `2`: `provider = mailjet`, `status = sent`
4. Restore the valid `MAILTRAP_PASSWORD`, run `php artisan config:cache`, and clear cooldowns with `php artisan mail:failover-status --reset`.

---

## 7. Inspecting Email Delivery Logs & Troubleshooting

### Database Logs (`email_delivery_logs`)
Every delivery attempt records `correlation_id`, `message_id`, `recipient`, `subject`, `provider`, `attempt`, `status` (`sent`, `failed`, `ambiguous`), `failure_category`, sanitized `failure_reason`, and `attempted_at`. **Passwords, API secrets, and email bodies are never stored.**

```sql
SELECT id, correlation_id, recipient, provider, attempt, status, failure_category, failure_reason, attempted_at
FROM email_delivery_logs
ORDER BY id DESC
LIMIT 25;
```

### Application Logs
Search Laravel logs (or Docker stderr logs):
```bash
docker compose --env-file .env.docker logs -f app queue | grep -E "SMTP|Email delivered|failover"
```

### Common SMTP Failure Categories
- **`configuration`**: Missing username/password or invalid port in `.env`. Run `php artisan mail:failover-status` to see exact validation messages.
- **`authentication`**: Wrong Mailtrap token or Mailjet API/Secret key (`535`). Rotate credentials and restart workers.
- **`connection`**: Outbound port `587` blocked by VPS firewall/provider, DNS failure, or TLS handshake error. Test outbound TCP connectivity from the container:
  ```bash
  docker compose --env-file .env.docker exec app php -r 'var_dump(fsockopen("live.smtp.mailtrap.io", 587, $e, $s, 5));'
  docker compose --env-file .env.docker exec app php -r 'var_dump(fsockopen("in-v3.mailjet.com", 587, $e, $s, 5));'
  ```
- **`quota`**: Provider rejected sending due to daily/monthly/plan limits. Provider automatically enters cooldown (`MAIL_FAILOVER_QUOTA_COOLDOWN_SECONDS`) while Mailjet handles traffic.
- **`timeout` (`status = ambiguous`)**: Network timed out *after* SMTP `DATA` transmission. Failover and queued retries halt automatically for that `correlation_id` to prevent duplicate emails.

---

## 8. Queue Workers & Docker Deployment

### Queue Worker Commands
- **Local / Non-Docker:**
  ```bash
  php artisan queue:work --queue=default --tries=3 --backoff=15,60,180 --timeout=90
  ```
- **Graceful Worker Restart (reload updated `.env` / config):**
  ```bash
  php artisan queue:restart
  ```
- **Inspect & Retry Failed Jobs:**
  ```bash
  php artisan queue:failed
  php artisan queue:retry all
  ```

### Docker Compose Deployment
`docker-compose.yml` passes `.env.docker` to `app`, `queue`, `backup-worker`, `scheduler`, and `migrate`, and `docker/entrypoint.sh` runs `php artisan optimize` on boot.

```bash
# 1. Update .env.docker with MAILTRAP_* and MAILJET_* credentials
# 2. Rebuild and recreate containers (runs migrations automatically via migrate service)
docker compose --env-file .env.docker up -d --build

# 3. Verify failover configuration inside the running app container
docker compose --env-file .env.docker exec app php artisan mail:failover-status

# 4. Restart queue workers safely after any env-only change
docker compose --env-file .env.docker up -d --force-recreate app queue scheduler
```
