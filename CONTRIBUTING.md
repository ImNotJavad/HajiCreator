# Contributing to HajiCreator

Thank you for your interest in contributing to **HajiCreator**!

## Architecture Overview

HajiCreator is a hybrid **Rust + Laravel** monorepo:
- [`engine/`](engine/) — Modular Rust Cargo workspace (`haji-domain`, `haji-infra`, `haji-bot`, `haji-server`) handling Telegram webhooks, multi-bot runtime, broadcasts, AI chat, and scheduled background jobs.
- [`hajibot/`](hajibot/) — Laravel 13 web panel, bot studio, marketplace, coin economy, RBAC admin console, and Obsidian Pro UI (Tailwind CSS v4 + Alpine.js + Vite).
- [`deploy/`](deploy/) — Production Dockerfiles, Docker Compose (MySQL 8.4 & PostgreSQL 16), Nginx, Caddy, and hardened Systemd unit.

## Local Development Setup

### Prerequisites
- Rust `1.82+` (`cargo`, `rustfmt`, `clippy`)
- PHP `8.3+` (with `pdo_sqlite`, `pdo_mysql`/`pdo_pgsql`, `mbstring`, `gd`, `zip`) & Composer 2
- Node.js `22+` & npm

### 1. Laravel Panel (`hajibot/`)
```bash
cd hajibot
cp .env.example .env
composer install
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm ci && npm run build
php artisan serve
```

### 2. Rust Engine (`engine/`)
```bash
cd engine
cargo run --bin haji-engine -- serve
```

## Verification Before Opening a Pull Request

Every PR must pass all checks locally (matching `.github/workflows/ci.yml`):

```bash
# Rust formatting, lints, and tests
cd engine
cargo fmt --all -- --check
cargo clippy --workspace --all-targets -- -D warnings
cargo test --workspace

# Laravel code style, tests, and frontend bundle
cd ../hajibot
./vendor/bin/pint --test
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit
npm run build
```

## Guidelines

1. **Multi-Database Compatibility:** Queries in both Rust (`haji-infra`) and Laravel (`hajibot/`) must work across **SQLite**, **MySQL 8.4**, and **PostgreSQL 16** (avoid MySQL-only `= 1` on boolean columns or `LIKE` case-insensitivity assumptions).
2. **Security by Default:**
   - Never log raw Telegram bot tokens, `APP_KEY`, `ENGINE_INTERNAL_SECRET`, or API keys.
   - All outbound user-configured URLs (RSS/API) must pass SSRF validation.
   - Always sanitize HTML in Telegram messages and escape Alpine/Blade expressions via `@js(...)`.
3. **Commit Messages:** Prefer concise, imperative Conventional Commits (`feat:`, `fix:`, `security:`, `docs:`, `chore:`).
