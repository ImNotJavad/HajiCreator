<div align="center">

<img src="docs/social-preview.jpg" alt="HajiCreator — Hybrid Rust + Laravel 13 Multi-Bot Telegram Studio" width="100%" />

# HajiCreator

**Hybrid Rust + Laravel 13 Multi-Bot Telegram Studio, File Uploader & Marketplace**

[![CI](https://github.com/ImNotJavad/HajiCreator/actions/workflows/ci.yml/badge.svg)](https://github.com/ImNotJavad/HajiCreator/actions/workflows/ci.yml)
[![Version: v1.0.0-beta](https://img.shields.io/badge/Version-v1.0.0--beta-f59e0b.svg)](CHANGELOG.md)
[![License: MIT](https://img.shields.io/badge/License-MIT-10b981.svg)](LICENSE)
[![Rust](https://img.shields.io/badge/Rust-1.82%2B-orange.svg)](engine/Cargo.toml)
[![Laravel](https://img.shields.io/badge/Laravel-13-red.svg)](hajibot/composer.json)
[![Built with Antigravity AI](https://img.shields.io/badge/Built%20with-Antigravity%20AI-6366f1.svg)](#ai-assisted-engineering-disclosure)

[نسخه فارسی (Persian Documentation)](README.fa.md) • [UI Showcase](#obsidian-pro-ui-showcase) • [60-Second Demo](#60-second-local-demo-no-telegram-token-required) • [Architecture](hajibot/docs/ARCHITECTURE.md) • [Roadmap](#roadmap-v100-beta--v100) • [Security Policy](SECURITY.md)

</div>

---

> [!CAUTION]
> **First Beta Release (`v1.0.0-beta`) — Use With Caution & At Your Own Risk**
>
> This is the **initial beta release (`v1.0.0-beta.1`)** of HajiCreator. **Be careful: no software is completely free of bugs, edge cases, or security risks**, and breaking changes may occur before `v1.0.0` stable.
>
> Before deploying to a live server or accepting real users and payments:
> - **Audit the configuration and code yourself** — never assume defaults or automated checks catch every scenario.
> - **Test thoroughly in an isolated staging environment** first (webhooks, permissions, payment callbacks, backups, and database migrations).
> - **Harden your deployment:** enforce HTTPS/TLS (`Caddy`/`Nginx`), set `APP_ENV=production` and `APP_DEBUG=false`, generate strong unique secrets (`APP_KEY`, `HAJIBOT_INSTALL_KEY`, `ENGINE_INTERNAL_SECRET`, `HAJIBOT_WEBHOOK_SECRET`, DB credentials), verify `ZARINPAL_SANDBOX=false` for live payments, restrict internal ports, and keep automated tested backups.
> - This software is provided **"AS IS"**, without warranty of any kind, under the [MIT License](LICENSE). You are solely responsible for how you configure, secure, and operate it.

---

## AI-Assisted Engineering Disclosure

**HajiCreator `v1.0.0-beta`** was architected, implemented, security-hardened, and documented in collaboration between **ImNotJavad** and **Antigravity** (Google DeepMind's agentic AI assistant).

While the codebase includes automated Rust tests, Laravel PHPUnit security/regression suites, strict linters (`rustfmt`, `clippy -D warnings`, `Laravel Pint`), Vite production build verification, and multi-database CI (**SQLite**, **MySQL 8.4**, **PostgreSQL 16**), AI-authored code can still contain subtle edge cases or logic mistakes. Human review, security auditing, and staged verification are strongly recommended before production use.

---

## Obsidian Pro UI Showcase

| Landing & Starter Templates (`/`) | Visual Bot Studio & Menu Builder (`/studio`) |
| --- | --- |
| ![HajiCreator Home](docs/screenshots/home.png) | ![HajiCreator Bot Studio](docs/screenshots/studio.png) |
| **Live Browser Bot Simulator (Rust `dry_run` + API Trace)** | **RBAC Admin Dashboard (Rust Health + 14-Day Jalali Chart)** |
| ![HajiCreator Live Simulator](docs/screenshots/simulator.png) | ![HajiCreator Admin Dashboard](docs/screenshots/admin.png) |

---

## Why Hybrid Rust + Laravel?

**HajiCreator** separates the high-concurrency Telegram hot path from the rich web studio and administration experience while sharing a single relational database (**SQLite**, **MySQL 8.4**, or **PostgreSQL 16**):

- **Rust Bot Engine (`engine/` — `haji-engine`)**: Handles every Telegram webhook (`POST /bot/webhook` and `POST /bot/webhook/{uuid}`) directly behind Nginx/Caddy with zero PHP-FPM overhead. Built with Axum, Tokio, SQLx, and lock-free `DashMap` caches, it powers nested menus, force-join checks, PNG CAPTCHA & Iranian phone verification, group anti-spam moderation, Gemini AI chat, keyset-cursor rate-limited broadcasts (`429 Retry-After` aware), and native background schedulers.
- **Laravel 13 Web Studio & Admin (`hajibot/`)**: Provides the Obsidian Pro RTL/Persian web interface (Tailwind CSS v4 + Alpine.js + Vite, zero external CDN dependencies), visual tree menu builder, live browser bot simulator (backed by Rust transactional `dry_run` rollback), file archive & signed downloads with QR codes, bot marketplace, coin wallet & Lucky Wheel, payment gateway integration, support tickets, and granular RBAC admin console (`/admin`).

```mermaid
flowchart LR
    TG["Telegram Bot API"] -->|"POST /bot/webhook & /bot/webhook/{uuid}"| EDGE["Nginx / Caddy Edge"]
    USR["Creators & Admins"] -->|"HTTPS Web UI"| EDGE
    EDGE -->|"Hot-Path Webhooks + /health"| RUST["HajiEngine (Rust / Axum :8088)"]
    EDGE -->|"Studio, Marketplace, Admin"| WEB["HajiWeb (Laravel 13 / PHP-FPM :9000)"]
    WEB <-->|"Internal Bridge /internal/v1/* (X-Haji-Engine-Secret)"| RUST
    RUST <--> DB[("MySQL 8.4 / PostgreSQL 16 / SQLite")]
    WEB <--> DB
```

---

## Key Capabilities

| Domain | Capabilities |
| --- | --- |
| **Multi-Bot Studio** | 6 starter templates, nested Reply & Inline menu trees, slash commands & keyword triggers, per-button channel lock, coin gate, password lock, click cap, expiration date, Blueprint JSON/code export & gated import, live browser simulator with true transactional `dry_run`. |
| **Security & Moderation** | PNG alphanumeric CAPTCHA (light & dark themes), phone-number gate (`+98` optional), group anti-link/anti-username/anti-forward, word filters & text replacements, warn-to-mute/ban escalation, fail-closed SSRF protection (ports 80/443, CGNAT/NAT64 & IPv4-mapped IPv6 blocking, safe validated redirects, 1 MiB cap), strict storage path containment. |
| **Media & Archive** | Multi-file bundles (local disk or Telegram `file_id` cache), web catalog & signed downloads, QR code data URIs, auto-delete/auto-edit timers, password protection (`bcrypt` with legacy plaintext auto-upgrade). |
| **AI & Integrations** | Built-in Google Gemini assistant node (server key or per-bot encrypted key using Laravel `APP_KEY` AES-256-CBC), RSS/XML feeds, external JSON APIs, custom bot KV database (`{GETDB_KEY}`), PNG stats charts, Telegram public channel search. |
| **Economy & Marketplace** | Coin wallet, peer transfers, referral rewards, rebalanced Lucky Wheel (`EV < cost`, daily spin cap), Zarinpal payment gateway + receipt review (`sandbox` driver blocked outside `local`/`testing`), instant bot ownership transfer with seller token/AI key scrubbing and webhook secret rotation. |
| **Operations** | Keyset-cursor broadcasts for Master & Child bots, native Rust scheduler (timed deletions, temp lock expiry, Jalali daily stats), `/health/live` liveness & authenticated `/health` readiness probes, structured JSON logs (`LOG_FORMAT=json`), graceful `SIGTERM` shutdown. |

---

## 60-Second Local Demo (No Telegram Token Required)

Want to try the Bot Studio, Live Browser Simulator, Marketplace, and Admin Dashboard locally without creating a Telegram bot first? `DemoSeeder` is strictly restricted to `local`/`testing` environments and populates a complete sandbox workspace:

```bash
# 1. Laravel panel + SQLite + local sandbox demo data
cd hajibot
cp .env.example .env
composer install
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan db:seed --class=DemoSeeder   # Or run `make demo` from repo root
npm ci && npm run build
php artisan serve

# 2. Rust Bot Engine (in a second terminal — powers the live browser simulator)
cd engine
cargo run --bin haji-engine -- serve
```

Then sign in at `http://127.0.0.1:8000/login` using the local-only demo account (`demo@hajicreator.local` / `demo123456`) and explore `/studio`, `/studio/bots/1/simulator`, `/marketplace`, and `/admin`.

---

## Production Deployment (Docker Compose & GHCR)

Docker builds both the Rust binary and Vite assets in multi-stage containers, runs database migrations automatically on boot, and shares `www-data` ownership across `haji-web` and `haji-engine`. Tagged releases (`v*`) also publish pre-built container images via `.github/workflows/docker-publish.yml` to:
- `ghcr.io/imnotjavad/hajicreator-engine`
- `ghcr.io/imnotjavad/hajicreator-web`

```bash
# 1. Clone and create your production .env
git clone https://github.com/ImNotJavad/HajiCreator.git
cd HajiCreator
cp hajibot/.env.production.example hajibot/.env

# 2. Generate APP_KEY and random secrets, then edit hajibot/.env
#    Set: APP_KEY, APP_URL, DB_PASSWORD, MYSQL_ROOT_PASSWORD,
#         HAJIBOT_BOT_TOKEN, HAJIBOT_BOT_USERNAME, HAJIBOT_OWNER_ID,
#         HAJIBOT_INSTALL_KEY, HAJIBOT_WEBHOOK_SECRET, ENGINE_INTERNAL_SECRET
openssl rand -hex 32

# 3. Build and start the full stack (Nginx + Rust Engine + Laravel Web + MySQL 8.4)
docker compose --env-file hajibot/.env -f deploy/docker-compose.yml up -d --build

# 4. Register the Master Bot webhook directly against the Rust engine
docker compose --env-file hajibot/.env -f deploy/docker-compose.yml exec haji-engine \
  haji-engine webhook set https://your-domain.example/bot/webhook
```

**Using PostgreSQL 16 instead of MySQL:** Set `DB_CONNECTION=pgsql`, `DB_HOST=postgres`, `DB_PORT=5432` in `hajibot/.env` and launch with the PostgreSQL Compose override (disables MySQL cleanly, no `MYSQL_ROOT_PASSWORD` required):

```bash
docker compose --env-file hajibot/.env -f deploy/docker-compose.yml -f deploy/docker-compose.postgres.yml up -d --build
```

> Put a TLS terminator (such as [`deploy/Caddyfile.example`](deploy/Caddyfile.example) or Cloudflare/Certbot) in front of port `80` because Telegram requires HTTPS for webhooks.

---

## Repository Layout

```text
HajiCreator/
├── engine/                           # Rust Cargo workspace (MSRV 1.82+, v1.0.0-beta.1)
│   ├── Cargo.toml
│   └── crates/
│       ├── haji-domain/              # Domain models, Jalali calendar, HTML escaping, PNG generator, Laravel AES-256-CBC crypto
│       ├── haji-infra/               # Multi-DB SQLx repository + scoped DbTx/SAVEPOINT, Telegram HTTP/2 client, Gemini AI, SSRF-safe feeds, DashMap cache
│       ├── haji-bot/                 # MasterBotEngine, ChildBotEngine, BroadcastWorker, Tokio Scheduler
│       └── haji-server/              # Axum HTTP server + CLI binary (`haji-engine`)
├── hajibot/                          # Laravel 13 web studio, marketplace, admin panel & Obsidian Pro UI
├── deploy/                           # Production Dockerfiles, Compose (MySQL 8.4 & PostgreSQL 16), Nginx, Caddy & Systemd
├── docs/                             # Social preview banner & live UI screenshots
└── .github/                          # Multi-DB CI, GHCR Docker publish workflow, Issue & PR templates
```

### CLI Commands (`haji-engine`)

```bash
haji-engine serve                      # Run Axum HTTP server + BroadcastWorker + Scheduler
haji-engine webhook set <HTTPS_URL>    # Configure Master Bot webhook + secret token
haji-engine webhook info               # Inspect current Telegram webhook status
haji-engine webhook delete             # Remove Master Bot webhook
haji-engine run-deletions --limit 200  # Process due scheduled deletions immediately
haji-engine run-expire-locks           # Expire timed lock channels immediately
haji-engine run-daily-stats            # Snapshot Jalali daily statistics immediately
```

---

## Essential Environment Variables

| Variable | Description |
| --- | --- |
| `APP_KEY` / `APP_PREVIOUS_KEYS` | Laravel 32-byte encryption key (shared by Rust to decrypt stored child bot tokens and custom AI keys). |
| `DB_CONNECTION` / `DB_*` | Supports `sqlite`, `mysql`, and `pgsql` across both Laravel and Rust (`DATABASE_URL` optional). |
| `HAJIBOT_BOT_TOKEN` | Master Bot token from `@BotFather`. |
| `HAJIBOT_OWNER_ID` | Numeric Telegram ID of the platform owner (`owner` role). |
| `HAJIBOT_ADMIN_IDS` | Optional comma-separated numeric Telegram IDs for staff admins (`admin` role, never `owner`). |
| `HAJIBOT_INSTALL_KEY` | High-entropy secret protecting `/health` and deriving default webhook secrets (placeholder rejected outside local/testing). |
| `APP_TIMEZONE` | Keep set to `UTC` so Laravel and Rust share identical DB timestamps (Jalali UI & daily schedules convert to `Asia/Tehran` automatically). |
| `ENGINE_INTERNAL_SECRET` | Shared secret (`X-Haji-Engine-Secret`) authenticating Laravel <-> Rust `/internal/v1/*` calls. |
| `TRUSTED_PROXIES` | Explicit proxy IPs/CIDRs (cached cleanly via `config/trustedproxy.php`) for accurate client IP & HTTPS detection behind Nginx/Caddy/Cloudflare. |
| `HAJIBOT_PAYMENT_DRIVER` | `zarinpal`, `disabled`, or `sandbox` (automatically forbidden in all non-`local`/`testing` environments, including `production` and `staging`). |
| `GEMINI_API_KEY` | Optional server-wide Google Gemini API key for AI chat nodes. |
| `LOG_FORMAT` | `pretty` (local) or `json` (production structured logs for Rust `haji-engine`). |

---

## Testing & Verification

```bash
# Run everything via Make
make lint
make test
make build
```

Or run each suite directly:

```bash
# Rust workspace
cd engine
cargo fmt --all -- --check
cargo clippy --workspace --all-targets --locked -- -D warnings
cargo test --workspace --locked

# Laravel panel & frontend
cd ../hajibot
php vendor/bin/pint --test
php vendor/bin/phpunit
npm run build
```

---

## Roadmap (`v1.0.0-beta` -> `v1.0.0`)

- [x] Hybrid Rust (`haji-engine`) + Laravel 13 core, visual Studio, Live `dry_run` Simulator, Marketplace & RBAC Admin
- [x] Multi-DB CI verification across SQLite, MySQL 8.4, and PostgreSQL 16 + automated GHCR Docker build workflow
- [x] 60-second local sandbox demo (`DemoSeeder`) & bilingual English/Persian documentation
- [ ] Bilingual English/Persian language switcher inside the Web Studio & Admin UI
- [ ] Additional payment drivers (Telegram Stars & extensible webhook gateway interface)
- [ ] Prometheus `/metrics` exporter & end-to-end Docker Compose smoke tests in CI
- [ ] Community security audit & `v1.0.0` stable release

---

## Contributing, Security & License

- Contributions and bug reports are welcome! Please read [CONTRIBUTING.md](CONTRIBUTING.md) and [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md).
- To report a security issue privately, follow [SECURITY.md](SECURITY.md).
- Released under the public open-source **[MIT License](LICENSE)**.
