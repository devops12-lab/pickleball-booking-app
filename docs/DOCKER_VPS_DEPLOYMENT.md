---
title: Ubuntu VPS Docker Compose deployment
category: System architecture
status: Implemented
order: 55
summary: Step-by-step guide to deploying CourtFlex on a fresh Ubuntu VPS using Docker Compose, including sudo user setup, SSH and UFW firewall hardening, kernel tuning, Nginx Proxy Manager + Let's Encrypt HTTPS, crontab & scheduled backups (02:00 AM Asia/Manila), queue workers, and high-concurrency scaling.
sources:
  - Dockerfile
  - docker-compose.yml
  - .env.docker.example
  - docker/entrypoint.sh
  - docker/nginx/nginx.conf
  - docker/nginx/default.conf
  - docker/php/php.ini
  - docker/php/www.conf
  - docker/mysql/my.cnf
  - docker/redis/redis.conf
  - config/database.php
  - config/database-backup.php
  - routes/console.php
---

# Deploying CourtFlex on a Fresh Ubuntu VPS with Docker Compose

This guide walks step by step through deploying **CourtFlex** (Laravel 13 / PHP 8.5, MySQL 8.4, Redis 7, Nginx, queue workers, dedicated backup worker, cron scheduler, and phpMyAdmin) onto a **fresh Ubuntu 24.04 LTS (or 22.04 LTS) VPS**.

---

## Architecture on the VPS

```
Internet (HTTPS :443 / HTTP :80)
        │
        ▼
Nginx Proxy Manager (jc21/nginx-proxy-manager:latest — TLS + Let's Encrypt)
        │  Admin UI on 127.0.0.1:81 (SSH tunnel)
        │  Forward: http://host.docker.internal:9000
        ▼
┌────────────────────────────────────────────────────────────────┐
│ Docker Compose Network (courtflex_internal — private)          │
│                                                                │
│  nginx (:9000 -> :80) ──► app (PHP 8.5-FPM, scalable replicas) │
│  migrate (one-shot init: migrate --force --isolated)           │
│  queue (2+ workers: --queue=default)                           │
│  backup-worker (1 worker: --queue=database-backups)            │
│  scheduler (schedule:work — all 6 cron jobs, 02:00 Asia/Manila)│
│  mysql (MySQL 8.4, internal only)                              │
│  redis (Redis 7, isolated DBs 0..3, internal only)             │
│  phpmyadmin (:9002 -> :80, blocked by UFW — use SSH tunnel)    │
└────────────────────────────────────────────────────────────────┘
```

### Target Plan & VPS Sizing (Baseline: KVM 2 — 2 vCPU / 8 GB RAM / 100 GB NVMe / 8 TB Bandwidth)

The default `.env.docker` settings in Step 6 are tuned specifically for a **KVM 2 VPS (2 vCPU Cores, 8 GB RAM, 100 GB NVMe, 8 TB Bandwidth)** so MySQL, Redis, PHP-FPM, queue workers, scheduled backups, and Nginx Proxy Manager run smoothly with ~1.7 GB RAM headroom and zero OOM risk.

#### KVM 2 (8 GB RAM) Memory Budget

| Component | Target RAM | KVM 2 Setting |
| --- | --- | --- |
| Ubuntu OS + Docker + Nginx Proxy Manager | ~700 MB | + 2 GB NVMe swap safety net |
| MySQL 8.4 (`mysql`) | ~2.8 GB | `MYSQL_INNODB_BUFFER_POOL_SIZE=2G`, `MYSQL_INNODB_REDO_LOG_CAPACITY=512M`, `MYSQL_MAX_CONNECTIONS=300` |
| Redis 7 (`redis`) | ~900 MB | `REDIS_MAXMEMORY=768mb` (leaves COW headroom for AOF/RDB forks) |
| PHP-FPM (`app`, 1 replica) | ~1.4 GB peak | `APP_REPLICAS=1`, `PHP_FPM_PM=dynamic`, `PHP_FPM_PM_MAX_CHILDREN=30` |
| Queue Workers (`queue`, 2 replicas) | ~250 MB | `QUEUE_REPLICAS=2` (`--memory=256` cap each) |
| Backup Worker + Scheduler + App Nginx + phpMyAdmin | ~300 MB | 1 replica each (`mysqldump` streams to disk) |
| **Total Peak Usage** | **~6.35 GB / 8 GB** | **~1.65 GB free for OS page cache & traffic spikes** |

#### Upgrade Path Beyond KVM 2

| Tier | Plan / Specs | Suggested `.env.docker` Overrides |
| --- | --- | --- |
| **Baseline (Current Target)** | **KVM 2** — 2 vCPU, 8 GB RAM, 100 GB NVMe, 8 TB BW | `MYSQL_INNODB_BUFFER_POOL_SIZE=2G`, `MYSQL_MAX_CONNECTIONS=300`, `REDIS_MAXMEMORY=768mb`, `APP_REPLICAS=1`, `QUEUE_REPLICAS=2`, `PHP_FPM_PM_MAX_CHILDREN=30` |
| **Vertical Growth** | **KVM 4 / KVM 8** — 4–8 vCPU, 16–32 GB RAM, 200–400 GB NVMe | `MYSQL_INNODB_BUFFER_POOL_SIZE=8G`–`16G`, `MYSQL_MAX_CONNECTIONS=1000`, `REDIS_MAXMEMORY=2gb`, `APP_REPLICAS=2`, `QUEUE_REPLICAS=4`, `PHP_FPM_PM=static`, `PHP_FPM_PM_MAX_CHILDREN=60` |
| **High Scale (1M+ users)** | Multi-node App + Managed MySQL 8.4 + Managed Redis | Point `DB_WRITE_HOST` + `DB_READ_HOSTS` to primary/replicas, split `REDIS_CACHE_HOST` / `REDIS_QUEUE_HOST` / `REDIS_SESSION_HOST`, `APP_REPLICAS=4+`, Cloudflare CDN + S3/R2 |

---

## Step 1: Initial Server Login & System Update

SSH into your fresh VPS as `root`:

```bash
ssh root@YOUR_VPS_IP
```

Update packages, install base utilities, and set the host timezone (optional — containers also manage `TZ` via `.env.docker`):

```bash
apt update && apt upgrade -y
apt install -y ca-certificates curl git ufw fail2ban unzip openssl cron
timedatectl set-timezone Asia/Manila
```

*(Recommended on KVM 2 — 8 GB RAM / 100 GB NVMe)* Create a 2 GB NVMe swap file as a safety buffer during Docker builds and Redis AOF rewrites:

```bash
fallocate -l 2G /swapfile
chmod 600 /swapfile
mkswap /swapfile
swapon /swapfile
echo '/swapfile none swap sw 0 0' | tee -a /etc/fstab
```

---

## Step 2: Create a Non-Root Deploy User & Configure `sudo` Permissions

Never run your application or daily deployments as `root`. Create a dedicated `deploy` user with `sudo` privileges:

```bash
# 1. Create the deploy user (you will be prompted to set a password)
adduser deploy

# 2. Grant sudo privileges
usermod -aG sudo deploy

# 3. Copy root's authorized SSH keys so you can SSH directly as deploy
rsync --archive --chown=deploy:deploy ~/.ssh /home/deploy
```

### Verify `deploy` SSH & `sudo` access before locking down `root`

Open a **second terminal window** on your local machine (keep the `root` session open as a safety net):

```bash
ssh deploy@YOUR_VPS_IP
sudo whoami   # Must output: root
```

Once confirmed, harden SSH in the `deploy` session:

```bash
sudo nano /etc/ssh/sshd_config
```

Ensure these directives are set:

```conf
PermitRootLogin no
PasswordAuthentication no
PubkeyAuthentication yes
```

Validate and reload SSH:

```bash
sudo sshd -t && sudo systemctl reload ssh
```

> [!TIP]
> **Optional passwordless `sudo` for CI/CD deployments:** Once `deploy` is added to the `docker` group in Step 4, `docker compose` commands run without `sudo`. Avoid granting unrestricted `NOPASSWD: ALL` in `sudoers`.

---

## Step 3: Configure Firewall (`ufw`) & High-Concurrency Kernel Limits

### 3.1 Firewall Rules (`ufw`)

Only expose **SSH (`22`)**, **HTTP (`80`)**, and **HTTPS (`443`)**. Keep ports **`81`** (Nginx Proxy Manager Admin UI), **`9000`** (internal app behind Nginx Proxy Manager), **`9002`** (phpMyAdmin), **`3306`** (MySQL), and **`6379`** (Redis) blocked from the public internet:

```bash
sudo ufw default deny incoming
sudo ufw default allow outgoing
sudo ufw allow OpenSSH
sudo ufw allow 80/tcp
sudo ufw allow 443/tcp
sudo ufw enable
sudo ufw status verbose
```

> [!WARNING]
> **Docker, UFW & Provider Firewall (e.g., Hostinger hPanel):** Docker directly manages `iptables` rules when a container publishes `0.0.0.0:PORT`. In your VPS provider's external firewall (such as Hostinger **hPanel → VPS → Security → Firewall**), create an allowlist permitting **only** TCP ports **`22` (SSH)**, **`80` (HTTP)**, and **`443` (HTTPS)** so ports `81` (NPM Admin), `9000`, and `9002` (phpMyAdmin) cannot be reached directly from the public internet.

### 3.2 Linux Kernel Tuning (1M+ User Concurrency)

Create `/etc/sysctl.d/99-courtflex.conf` so the host kernel supports high socket backlogs, file descriptors (`65535`), and Redis AOF background saves:

```bash
sudo tee /etc/sysctl.d/99-courtflex.conf > /dev/null <<'EOF'
# High concurrent socket backlog (matches Nginx & PHP-FPM listen.backlog=65535)
net.core.somaxconn = 65535
net.ipv4.tcp_max_syn_backlog = 65535
net.core.netdev_max_backlog = 65535

# File descriptors
fs.file-max = 2097152

# Fast TIME_WAIT socket recycling under high RPS
net.ipv4.tcp_tw_reuse = 1
net.ipv4.ip_local_port_range = 1024 65535

# Required by Redis to prevent background AOF/RDB fork failures under memory pressure
vm.overcommit_memory = 1

# Prefer keeping MySQL/Redis in 8 GB RAM and use NVMe swap only as a safety buffer
vm.swappiness = 10
EOF

sudo sysctl --system
```

---

## Step 4: Install Docker Engine & Docker Compose Plugin

Run these commands as `deploy` (using `sudo`):

```bash
# 1. Add Docker's official GPG key
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc

# 2. Add Docker's official Ubuntu APT repository
echo \
  "deb [arch=$(dpkg --print-architecture) signed-by=/etc/apt/keyrings/docker.asc] https://download.docker.com/linux/ubuntu \
  $(. /etc/os-release && echo "$VERSION_CODENAME") stable" | \
  sudo tee /etc/apt/sources.list.d/docker.list > /dev/null

# 3. Install Docker Engine, Buildx, and Compose v2 plugin
sudo apt update
sudo apt install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin

# 4. Enable Docker daemon on boot
sudo systemctl enable --now docker

# 5. Grant the deploy user permission to run docker without sudo
sudo usermod -aG docker deploy
```

Apply the new `docker` group membership (either log out and SSH back in, or run `newgrp docker`):

```bash
newgrp docker
docker --version
docker compose version
```

---

## Step 5: Clone the Repository & Set Directory Permissions

Create the application directory owned by `deploy:deploy`:

```bash
sudo mkdir -p /var/www/courtflex-backend
sudo chown -R deploy:deploy /var/www/courtflex-backend
```

Clone your repository into `/var/www/courtflex-backend`:

```bash
git clone <YOUR_GIT_REPOSITORY_URL> /var/www/courtflex-backend
cd /var/www/courtflex-backend
```

Ensure executable permissions on scripts if needed (Docker's `Dockerfile` also applies `chmod +x` to `docker/entrypoint.sh` during image build):

```bash
chmod 755 /var/www/courtflex-backend
```

---

## Step 6: Configure Production `.env.docker` & Permissions

Copy the production template and immediately restrict file permissions to `600` (readable/writable only by `deploy`):

```bash
cp .env.docker.example .env.docker
chmod 600 .env.docker
```

Generate strong random secrets:

```bash
echo "APP_KEY=base64:$(openssl rand -base64 32)"
echo "DB_PASSWORD=$(openssl rand -base64 24 | tr -dc 'A-Za-z0-9' | head -c 28)"
echo "DB_ROOT_PASSWORD=$(openssl rand -base64 24 | tr -dc 'A-Za-z0-9' | head -c 32)"
echo "REDIS_PASSWORD=$(openssl rand -base64 24 | tr -dc 'A-Za-z0-9' | head -c 32)"
```

Edit `.env.docker`:

```bash
nano .env.docker
```

Update these required production values (pre-tuned for **KVM 2: 2 vCPU / 8 GB RAM / 100 GB NVMe**):

```env
# Ports & Horizontal Scaling (tuned for KVM 2: 2 vCPU / 8 GB RAM)
APP_HTTP_PORT=9000
PMA_HTTP_PORT=9002
APP_REPLICAS=1
QUEUE_REPLICAS=2
PHP_FPM_PM=dynamic
PHP_FPM_PM_MAX_CHILDREN=30
PHP_FPM_PM_START_SERVERS=6
PHP_FPM_PM_MIN_SPARE_SERVERS=4
PHP_FPM_PM_MAX_SPARE_SERVERS=12
PHP_FPM_PM_MAX_REQUESTS=1000

# Application (APP_URL is enforced as canonical base URL & HTTPS scheme in production)
APP_NAME=CourtFlex
APP_ENV=production
APP_KEY=base64:<PASTE_GENERATED_APP_KEY>
APP_DEBUG=false
APP_URL=https://api.yourdomain.com
APP_TIMEZONE=UTC
TRUSTED_PROXIES=10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,127.0.0.1

# MySQL 8.4 (KVM 2: 2G buffer pool + 300 max connections fits safely in 8 GB RAM)
DB_CONNECTION=mysql
DB_HOST=mysql
DB_DATABASE=courtflex
DB_USERNAME=courtflex_app
DB_PASSWORD=<PASTE_GENERATED_DB_PASSWORD>
DB_ROOT_PASSWORD=<PASTE_GENERATED_DB_ROOT_PASSWORD>
MYSQL_MAX_CONNECTIONS=300
MYSQL_INNODB_BUFFER_POOL_SIZE=2G
MYSQL_INNODB_REDO_LOG_CAPACITY=512M

# Redis 7 (isolated DBs: 0=locks, 1=cache, 2=queues, 3=sessions; 768mb fits KVM 2 safely)
REDIS_PASSWORD=<PASTE_GENERATED_REDIS_PASSWORD>
REDIS_MAXMEMORY=768mb
CACHE_STORE=redis
SESSION_DRIVER=redis
SESSION_STORE=redis_sessions
QUEUE_CONNECTION=redis
REDIS_QUEUE_CONNECTION=queue

# Frontend, CORS & Sanctum
FRONTEND_URL=https://app.yourdomain.com
FRONTEND_ALLOWED_ORIGINS=https://app.yourdomain.com,https://www.yourdomain.com
SANCTUM_STATEFUL_DOMAINS=app.yourdomain.com,www.yourdomain.com
SESSION_SECURE_COOKIE=true
SESSION_ENCRYPT=true

# Scheduled Database Backups (all 4 run at 02:00 AM Asia/Manila)
DB_BACKUP_ENABLED=true
DB_BACKUP_DAILY_TIME=02:00
DB_BACKUP_WEEKLY_TIME=02:00
DB_BACKUP_MONTHLY_TIME=02:00
DB_BACKUP_YEARLY_ENABLED=true
DB_BACKUP_YEARLY_TIME=02:00
DB_BACKUP_YEARLY_MONTH=1
DB_BACKUP_YEARLY_DAY=1
DB_BACKUP_YEARLY_RETENTION=5
DB_BACKUP_TIMEZONE=Asia/Manila

# Documentation Portals (set to false in production if you want them hidden)
API_DOCS_ENABLED=true
DATA_MODEL_DOCS_ENABLED=true
WORKFLOW_DOCS_ENABLED=true

# Mail (configure your SMTP / SES / Mailgun credentials)
MAIL_MAILER=smtp
MAIL_HOST=smtp.yourprovider.com
MAIL_PORT=587
MAIL_USERNAME=<SMTP_USER>
MAIL_PASSWORD=<SMTP_PASS>
MAIL_FROM_ADDRESS="noreply@yourdomain.com"
```

Verify `.env.docker` permissions:

```bash
ls -la .env.docker
# Expected: -rw------- 1 deploy deploy ... .env.docker
```

---

## Step 7: Build & Launch the Docker Compose Stack

Build the multi-stage images (Vite 8 frontend assets, PHP 8.5 + extensions + MySQL/PostgreSQL/SQLite clients, Composer `--no-dev`, Nginx) and start all services:

```bash
cd /var/www/courtflex-backend
docker compose up -d --build
```

> [!NOTE]
> Plain `docker compose up -d --build` works directly without `--env-file` because every container reads `.env.docker` via `env_file:`. During startup, the one-shot `migrate` service waits for `mysql` and `redis` to become healthy, runs `php artisan migrate --force --isolated`, creates the `public/storage` symlink, and exits `0` before `app`, `queue`, `backup-worker`, `scheduler`, and `nginx` start.

Confirm every service is healthy:

```bash
docker compose ps -a
```

Expected state:
- `migrate`: `Exited (0)`
- `mysql`, `redis`, `app`, `nginx`, `queue` (`queue-1`, `queue-2`), `backup-worker`, `scheduler`, `phpmyadmin`: `Up ... (healthy)`

---

## Step 8: First-Time Database Seeding & Admin Account Setup

Run structural seeders (roles, permissions, platform defaults, geo locations) and create the first system administrator:

```bash
docker compose exec app php artisan db:seed --force
docker compose exec app php artisan admin:create
```

Turn on two-step sign-in for every admin account before going live. Admins do it themselves under **Profile → Two-step sign-in**; system administrators use the first command below. The second one lets an admin back in after losing their phone:

```bash
docker compose exec app php artisan admin:two-step sysadmin@example.com
docker compose exec app php artisan admin:two-step admin@example.com --disable
```

---

## Step 9: Configure Nginx Proxy Manager & Free HTTPS (Let's Encrypt)

Instead of installing host Nginx and Certbot manually, run **Nginx Proxy Manager (NPM)** in Docker following the [official Nginx Proxy Manager guide](https://nginxproxymanager.com/guide/). NPM manages ports `80` and `443`, routes domains via a web UI, and automatically issues and renews Let's Encrypt SSL certificates.

> [!NOTE]
> Make sure no host web server (Apache/Nginx) is occupying ports `80` or `443` on the fresh VPS (`sudo ss -tulpn | grep -E ':80|:443'`).

### 9.1 Create the Nginx Proxy Manager Stack

Point your domain's DNS `A` record (`api.yourdomain.com`) to `YOUR_VPS_IP`, then create `/opt/nginx-proxy-manager` owned by `deploy`:

```bash
sudo mkdir -p /opt/nginx-proxy-manager
sudo chown -R deploy:deploy /opt/nginx-proxy-manager
cd /opt/nginx-proxy-manager
```

Create `/opt/nginx-proxy-manager/compose.yaml`:

```bash
cat <<'EOF' > /opt/nginx-proxy-manager/compose.yaml
services:
  npm:
    image: jc21/nginx-proxy-manager:latest
    restart: unless-stopped
    ports:
      - "80:80"             # Public HTTP (Let's Encrypt challenges & HTTPS redirect)
      - "443:443"           # Public HTTPS
      - "127.0.0.1:81:81"   # Admin Web UI (loopback only — access via SSH tunnel)
    environment:
      TZ: "Asia/Manila"
    extra_hosts:
      - "host.docker.internal:host-gateway"
    volumes:
      - ./data:/data
      - ./letsencrypt:/etc/letsencrypt
EOF
```

Start Nginx Proxy Manager:

```bash
docker compose up -d
docker compose ps
```

### 9.2 Access the Nginx Proxy Manager Admin UI Securely

Because port `81` is bound to `127.0.0.1` for security, open an SSH tunnel from your local workstation:

```bash
ssh -L 81:127.0.0.1:81 deploy@YOUR_VPS_IP
```

Open **`http://localhost:81`** (or `http://127.0.0.1:81`) in your browser:
- Current NPM versions prompt you to create your admin account on first launch.
- Older NPM versions use the default credentials `admin@example.com` / `changeme` and immediately require changing them on first login.

### 9.3 Add the CourtFlex Proxy Host & SSL Certificate

In the Nginx Proxy Manager Admin UI, go to **Hosts → Proxy Hosts → Add Proxy Host** and configure all three tabs:

1. **Details tab:**
   - **Domain Names:** `api.yourdomain.com`
   - **Scheme:** `http`
   - **Forward Hostname / IP:** `host.docker.internal`
   - **Forward Port:** `9000`
   - Enable **Block Common Exploits** and **Websockets Support**.
2. **SSL tab:**
   - **SSL Certificate:** select **Request a new SSL Certificate**
   - Enable **Force SSL**, **HTTP/2 Support**, and **HSTS Enabled**
   - Enter your email address for Let's Encrypt renewal notices and toggle **I Agree to the Let's Encrypt Terms of Service**.
3. **Advanced tab → Custom Nginx Configuration:**
   Paste the snippet below so 50 MB SQL database backup uploads and long API operations do not hit default Nginx limits (`413` / `504`):
   ```nginx
   client_max_body_size 64M;
   proxy_connect_timeout 10s;
   proxy_send_timeout 120s;
   proxy_read_timeout 120s;
   ```
4. Click **Save**. NPM automatically requests the Let's Encrypt certificate, enables HTTPS on `https://api.yourdomain.com`, forwards `X-Forwarded-For` / `X-Forwarded-Proto` headers to CourtFlex, and auto-renews certificates in the background.

---

## Step 10: Set Up Host `crontab` (Scheduled Tasks & VPS Maintenance)

CourtFlex registers **6 scheduled Laravel commands** in `routes/console.php`:

| Command | Schedule | Purpose |
| --- | --- | --- |
| `sanctum:prune-expired --hours=24` | Daily (`00:00` `APP_TIMEZONE`) | Removes expired Sanctum API tokens |
| `database:backup-schedule-run` | Every minute (`withoutOverlapping`, `onOneServer`) | Dispatches daily, weekly, monthly, and yearly backups (`02:00 AM Asia/Manila`) |
| `database:backup-cleanup` | Daily at `04:30 AM Asia/Manila` (`20:30 UTC`) | Enforces backup retention counts (`7d / 4w / 12m / 5y`) |
| `subscriptions:generate-renewals` | Daily at `06:00` (`APP_TIMEZONE`) | Generates renewal invoices for expiring subscriptions |
| `subscriptions:process-downgrades` | Daily at `06:15` (`APP_TIMEZONE`) | Applies scheduled plan downgrades |
| `subscriptions:process-expiration` | Daily at `06:30` (`APP_TIMEZONE`) | Expires unpaid or lapsed subscriptions |

> [!WARNING]
> **Do not run both schedulers at once:** By default, `docker-compose.yml` already runs a dedicated **`scheduler`** container (`php artisan schedule:work --no-interaction`). Choose **Option A** (keep the `scheduler` container + use host `crontab` for VPS/Docker maintenance) **or** **Option B** (disable the `scheduler` container and trigger Laravel's scheduler from host `crontab`).

### 10.1 Ensure the Ubuntu `cron` Service Is Installed & Running

Run as `deploy`:

```bash
sudo apt install -y cron
sudo systemctl enable --now cron
sudo systemctl status cron --no-pager
```

### 10.2 Option A (Recommended): Host `crontab` for VPS Maintenance Only

Keep the Docker `scheduler` container handling Laravel's 6 cron jobs, and configure the `deploy` user's crontab for weekly Docker cleanup (to protect your 100 GB NVMe disk) and periodic health checks.

Open the `deploy` user's crontab (**do not** use `sudo crontab -e` — run it as `deploy`, which already has `docker` group access):

```bash
crontab -e
```

*(If prompted to select an editor on first run, choose `1` for `nano`.)*

Add these lines at the bottom of the file:

```cron
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Manila

# Every Sunday at 03:30 AM Asia/Manila — reclaim dangling Docker images & old build cache (> 7 days)
30 3 * * 0 /usr/bin/docker image prune -f && /usr/bin/docker builder prune -f --filter "until=168h" 2>&1 | /usr/bin/logger -t courtflex-cron
```

Save and exit (`Ctrl+O`, `Enter`, `Ctrl+X`).

### 10.3 Option B (Alternative): Run Laravel `schedule:run` via Host `crontab`

If you prefer traditional Linux `crontab` instead of the always-on `scheduler` container (saves ~60–80 MB RAM on KVM 2):

1. Scale the `scheduler` container down to `0` so it does not run alongside host cron:

```bash
cd /var/www/courtflex-backend
docker compose up -d --scale scheduler=0 --remove-orphans
```

*(To make this permanent across future `docker compose up -d` runs, remove or comment out the `scheduler` service in `docker-compose.yml`.)*

2. Open the `deploy` user's crontab:

```bash
crontab -e
```

3. Add the Laravel scheduler entry (note `-T` is **required** because cron has no interactive TTY, and `logger` routes output to `systemd-journald` with automatic log rotation):

```cron
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
CRON_TZ=Asia/Manila

# Run Laravel Scheduler every minute inside the app container
* * * * * cd /var/www/courtflex-backend && /usr/bin/docker compose exec -T app php artisan schedule:run --no-interaction 2>&1 | /usr/bin/logger -t courtflex-scheduler

# Every Sunday at 03:30 AM Asia/Manila — reclaim dangling Docker images & old build cache (> 7 days)
30 3 * * 0 /usr/bin/docker image prune -f && /usr/bin/docker builder prune -f --filter "until=168h" 2>&1 | /usr/bin/logger -t courtflex-cron
```

### 10.4 Verify `crontab` Execution & Logs

```bash
# 1. Confirm the deploy user's crontab entries are saved
crontab -l

# 2. Test the exact cron command manually (Option B)
cd /var/www/courtflex-backend && /usr/bin/docker compose exec -T app php artisan schedule:run --no-interaction

# 3. Inspect cron daemon execution history
sudo journalctl -u cron -n 30 --no-pager

# 4. Inspect output logged by CourtFlex cron jobs
sudo journalctl -t courtflex-scheduler -n 30 --no-pager
sudo journalctl -t courtflex-cron -n 30 --no-pager
```

---

## Step 11: Post-Deployment Verification Checklist

Run these checks on the VPS after deployment:

```bash
# 1. Verify HTTPS health check
curl -fsS -o /dev/null -w "UP HTTP %{http_code}\n" https://api.yourdomain.com/up

# 2. Verify API endpoint & MySQL connectivity
curl -fsS https://api.yourdomain.com/api/v1/public/app-config

# 3. Verify all 6 scheduled cron jobs inside scheduler (cleanup at 20:30 UTC = 04:30 AM Asia/Manila)
docker compose exec scheduler php artisan schedule:list

# 4. Verify daily, weekly, monthly, and yearly backup schedules at 02:00 AM Asia/Manila
docker compose exec app php artisan tinker --execute='app(\App\Services\DatabaseBackupScheduleService::class)->ensureDefaults()->each(fn($s) => print("{$s->frequency->value}: {$s->execution_time} {$s->timezone} -> {$s->next_run_at->setTimezone(\"Asia/Manila\")}\n"));'

# 5. Trigger a live queued backup (processed by backup-worker via Redis)
docker compose exec app php artisan database:backup

# 6. Check container logs for errors
docker compose logs --tail=50 app queue backup-worker scheduler
```

### Accessing phpMyAdmin Securely (SSH Tunnel)

Because port `9002` should never be open to the public internet, open an SSH tunnel from your local workstation whenever you need phpMyAdmin:

```bash
ssh -L 9002:127.0.0.1:9002 deploy@YOUR_VPS_IP
```

Then open **`http://localhost:9002`** (or `http://127.0.0.1:9002`) in your local browser and log in with `DB_USERNAME` / `DB_PASSWORD` from `.env.docker`.

### Telegram Database Backup Bot (Off-Site `.sql.gz` Archive & Remote Triggers)

CourtFlex includes a built-in Telegram bot that automatically mirrors every completed backup (`manual`, `daily`, `weekly`, `monthly`, `yearly`) as a gzipped `.sql.gz` archive (auto-split into `<= 45 MB` parts if needed) into a private Telegram channel/chat, and lets allowlisted admins trigger backups directly from Telegram (`/menu`, `/backup_daily`, `/backup_weekly`, `/backup_monthly`, `/backup_yearly`, `/backup_manual`, `/status`, `/list`, `/schedules`).

1. **Create your bot & private backup channel:**
   - Message `@BotFather` in Telegram → `/newbot` → copy the **Bot Token**.
   - Get your numeric Telegram **User ID** (e.g., via `@userinfobot`).
   - Create a **Private Channel** (e.g., `CourtFlex DB Backups`), add your bot as an **Administrator** (with permission to post messages), and get the channel's numeric ID (starts with `-100...`).
2. **Generate a webhook secret & update `.env.docker`:**
   ```bash
   echo "TELEGRAM_BACKUP_WEBHOOK_SECRET=$(openssl rand -hex 32)"
   ```
   Set these values in `/var/www/courtflex-backend/.env.docker`:
   ```env
   TELEGRAM_BACKUP_ENABLED=true
   TELEGRAM_BACKUP_BOT_TOKEN=<BOT_FATHER_TOKEN>
   TELEGRAM_BACKUP_CHAT_ID=-100<YOUR_PRIVATE_CHANNEL_ID>
   TELEGRAM_BACKUP_ALLOWED_USER_IDS=<YOUR_NUMERIC_USER_ID>
   TELEGRAM_BACKUP_WEBHOOK_SECRET=<GENERATED_HEX_SECRET>
   TELEGRAM_BACKUP_AUTO_UPLOAD=true
   TELEGRAM_BACKUP_NOTIFY_ON_FAILURE=true
   ```
3. **Apply changes & register the HTTPS webhook + slash-command menu:**
   ```bash
   cd /var/www/courtflex-backend
   docker compose up -d
   docker compose exec app php artisan telegram:backup-bot:set-webhook
   docker compose exec app php artisan telegram:backup-bot:set-webhook --info
   ```
4. **Test immediately:**
   - Message your bot `/menu` or `/backup_daily` in Telegram — it queues the backup immediately and uploads the `.sql.gz` archive to your private channel once `backup-worker` finishes.
   - To manually upload/retry an existing completed backup: `docker compose exec app php artisan telegram:backup-bot:sync --sync`.
   - For local development without a public HTTPS URL, run `php artisan telegram:backup-bot:poll` instead of registering a webhook.

---

## Step 12: Ongoing Deployments, Scaling & Operations

### Deploying Updates

```bash
cd /var/www/courtflex-backend
git pull origin main
docker compose up -d --build

# Reclaim unused build layers to preserve your 100 GB NVMe disk
docker image prune -f
```

> [!TIP]
> **100 GB NVMe & 8 TB Bandwidth Hygiene (KVM 2):**
> - Container logs are automatically rotated (`20 MB × 5 files` per service).
> - With default backup retention (`7 daily + 4 weekly + 12 monthly + 5 yearly = 28 dumps`), monitor disk usage periodically with `df -h` and `docker system df`. Once individual SQL dumps exceed ~1 GB, configure off-server S3/R2 backup storage (`DB_BACKUP_DISK=s3` or `r2` after installing `league/flysystem-aws-s3-v3`).
> - Put Cloudflare (free tier) in front of `api.yourdomain.com` and `/storage/` uploads to offload static traffic and stay comfortably within the 8 TB monthly bandwidth allowance.

The `migrate` service automatically runs any new migrations (`--force --isolated`), and every PHP container rebuilds its Laravel caches (`php artisan optimize`) on startup.

### Applying `.env.docker` Changes (e.g., Toggling Docs or Scaling Replicas)

Whenever you edit `.env.docker`, run:

```bash
docker compose up -d
```

Docker Compose recreates only the affected containers and refreshes Laravel's cached configuration.

### Horizontal Scaling (1M+ Users)

In `.env.docker`, increase replicas and tuning without rebuilding images:

```env
APP_REPLICAS=4
QUEUE_REPLICAS=4
PHP_FPM_PM=static
PHP_FPM_PM_MAX_CHILDREN=100
MYSQL_INNODB_BUFFER_POOL_SIZE=16G
MYSQL_INNODB_REDO_LOG_CAPACITY=4G
MYSQL_MAX_CONNECTIONS=2000
REDIS_MAXMEMORY=4gb
```

Then apply:

```bash
docker compose --env-file .env.docker up -d
```

*(Note: `--env-file .env.docker` is only needed when changing host-interpolated Compose fields like `APP_REPLICAS`, `QUEUE_REPLICAS`, `APP_HTTP_PORT`, or `PMA_HTTP_PORT`.)*

### Useful Maintenance Commands

```bash
# View live logs per service
docker compose logs -f app nginx
docker compose logs -f queue backup-worker scheduler

# Gracefully restart queue workers
docker compose exec app php artisan queue:restart

# Toggle maintenance mode across ALL containers (Redis cache-backed)
docker compose exec app php artisan down
docker compose exec app php artisan up

# Inspect failed jobs
docker compose exec app php artisan queue:failed

# Check container resource usage
docker stats --no-stream
```

---

## Troubleshooting

| Symptom | Cause | Resolution |
| --- | --- | --- |
| `permission denied` running `docker compose` | User not yet in `docker` group | Run `sudo usermod -aG docker $USER`, log out, and SSH back in |
| `502 Bad Gateway` on public HTTPS domain | Nginx Proxy Manager cannot reach `host.docker.internal:9000` or Docker `app` unhealthy | Verify `extra_hosts` in NPM `compose.yaml`, `docker compose ps`, and `docker compose logs app nginx` |
| `413 Request Entity Too Large` on SQL backup upload | NPM Proxy Host missing `client_max_body_size 64M;` | Add `client_max_body_size 64M;` in the NPM Proxy Host **Advanced** tab and save |
| `404` on `/docs-api-endpoints` | `API_DOCS_ENABLED=false` in `.env.docker` | Set `API_DOCS_ENABLED=true` in `.env.docker` and run `docker compose up -d` |
| Backup stays `pending` | `backup-worker` not running or Redis unreachable | Check `docker compose ps backup-worker` and `docker compose logs backup-worker` |
| Scheduled backups not triggering | `scheduler` container stopped, host `crontab` missing, or wrong timezone | Check `docker compose logs scheduler` (Option A) or `crontab -l` + `sudo journalctl -t courtflex-scheduler -n 30` (Option B), and verify `DB_BACKUP_TIMEZONE=Asia/Manila` |
| Host `crontab` fails with `the input device is not a TTY` | Missing `-T` flag on `docker compose exec` | Always use `docker compose exec -T app php artisan schedule:run --no-interaction` inside cron jobs |
| Rate limiter blocking all users together | External proxy headers not trusted | Set `TRUSTED_PROXIES=10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,127.0.0.1` in `.env.docker`, not `*`, which trusts only the last proxy. Behind Cloudflare, add its ranges too |
