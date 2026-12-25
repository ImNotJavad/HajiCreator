# Changelog

All notable changes to **HajiCreator** are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [1.0.0-beta.1] - 2026-12-25

> **First Beta Release (`v1.0.0-beta`)** — Architected, implemented, hardened, and documented in collaboration with **Antigravity** (Google DeepMind's agentic AI assistant) and **ImNotJavad**. Please audit configuration and test in staging before production deployment; bugs and security risks are always possible in beta software.

### Added
- **Hybrid Rust + Laravel 13 Architecture:**
  - Modular Rust workspace (`haji-domain`, `haji-infra`, `haji-bot`, `haji-server`) handling Telegram webhooks (`/bot/webhook`, `/bot/webhook/{uuid}`), multi-bot menu runtime, broadcasts, Gemini AI chat, and Tokio background schedulers.
  - True transactional `DbTx` simulator `dry_run` mode in Rust (`begin_scoped()` / `rollback_scoped()` with nested `SAVEPOINT` support) and isolated per-request cache so live browser simulations leave zero persisted side effects.
  - Master Bot admin ticket callbacks (`reply|`, `tktclose|`) and `admin_ticket_reply` interactive flow inside Rust `MasterBotEngine`.
  - `/health/live` unauthenticated liveness endpoint and hardened `/health` readiness check (`X-Health-Key` / `Authorization: Bearer`) monitoring DB and worker heartbeats.
  - JSON structured logging (`LOG_FORMAT=json`), graceful `SIGINT`/`SIGTERM` shutdown, concurrency limiting, and per-route timeouts in `haji-server`.
- **Multi-Database Compatibility & Schema Hardening:**
  - Full **SQLite**, **MySQL 8.4**, and **PostgreSQL 16** compatibility across both SQLx (`haji-infra`) and Laravel Eloquent/migrations (`hajibot/`), standardized on UTC storage timestamps (`APP_TIMEZONE=UTC`) with Tehran Jalali UI formatting and daily scheduling.
  - Hardening migration adding unique constraints (`managed_bots.token_hash`, `coin_orders.authority`, `bot_kv_entries.member_scope_key`), composite indexes, child broadcast resume cursors (`last_member_id`, `started_at`, `finished_at`), and foreign-key cascades.
- **Production Deployment & Open-Source Tooling:**
  - Multi-stage Dockerfiles (`Dockerfile.engine`, `Dockerfile.web`), cold-start `docker-entrypoint-web.sh`, shared `www-data` UID/GID across web & engine, PHP `uploads.ini`, Nginx hardening, Caddyfile example, PostgreSQL 16 Compose override (`docker-compose.postgres.yml`), and sandboxed Systemd unit.
  - GitHub Actions CI (`rust`, `laravel-sqlite`, `laravel-mysql`, `laravel-postgres`, `frontend`), GHCR Docker publish workflow (`docker-publish.yml`), issue/PR templates, `Makefile` (with `make demo`), local-only `DemoSeeder`, `SECURITY.md`, `CONTRIBUTING.md`, `CODE_OF_CONDUCT.md`, MIT `LICENSE`, real UI screenshots, social preview banner, and bilingual English + Persian documentation (`README.md`, `README.fa.md`).

### Security
- Eliminated stored XSS vectors in simulator Blade templates (`@js(...)`) and hardened Telegram HTML renderer (`renderTgHtml`).
- Added fail-closed SSRF validation (ports 80/443, CGNAT/NAT64 & IPv4-mapped IPv6 blocking, DNS resolution checks, validated redirects, 1 MiB response cap) in both Rust and PHP.
- Enforced strict path-traversal containment on bundle storage reads in both Rust and PHP.
- Blocked `sandbox` payment driver outside `local`/`testing` (including `production` and `staging`) and removed silent Zarinpal-to-sandbox fallback.
- Separated `HAJIBOT_ADMIN_IDS` (`admin` role) from `HAJIBOT_OWNER_ID` (`owner` role) across Rust and Laravel, and enforced private-chat checks before admin command routing in Master Bot.
- Rebalanced Lucky Wheel probabilities (`EV < spin cost`, default child cost `15`) and enforced daily spin caps (`20/day`).
- Enforced child-bot resource isolation (cascading deletion of child locks, scheduled deletions, and bundles; private bundle IDOR guard; `allow_blueprint_share` gate; scrubbing seller tokens, encrypted AI keys, and `owner` membership on marketplace transfer).
- Fixed Telegram widget login replay window (`300s` + replay cache), switched `TelegramClient` to immutable token cloning (`withToken()`) and `scoped()` container binding, and bound `RustEngineClient` as `scoped()` with transaction-aware post-commit cache invalidation.
