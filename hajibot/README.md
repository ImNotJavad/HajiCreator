# HajiCreator Web Panel & Studio (`hajibot/`) — v1.0.0-beta

This directory contains the **Laravel 13** web panel, no-code bot studio, marketplace, coin economy, public file archive, and RBAC admin console (**Obsidian Pro UI**) for **HajiCreator** (`v1.0.0-beta`, co-engineered with Antigravity AI).

Telegram webhook execution, multi-bot runtime, broadcasts, and bot background schedulers are handled natively by the companion **Rust engine** in [`../engine`](../engine).

> See the root [README.md](../README.md) (English) or [README.fa.md](../README.fa.md) (Persian) for full Docker Compose, PostgreSQL/MySQL, and Systemd deployment instructions, plus [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) and [docs/MIGRATION.md](docs/MIGRATION.md).

## Responsibilities

- **Public Web & File Archive:** `/`, `/files`, `/f/{code}` (QR code data URI, password gate with legacy upgrade, signed downloads `/download/{bundle}/{item}`), and `/tools`.
- **Bot Studio (`/studio`):** Visual nested menu/node editor, per-bot file uploads & force-join locks, moderation & text rules, custom KV database, member CRM, support inbox, live broadcast progress polling, Blueprint export/import, and browser live simulator (`/studio/bots/{bot}/simulator`).
- **Marketplace & Economy (`/marketplace`, `/coins`):** Bot/bundle listings with atomic ownership transfer (scrubbing seller secrets), coin wallet, transfers, referrals, rebalanced Lucky Wheel, and Zarinpal/receipt checkout.
- **Admin Console (`/admin`):** Granular RBAC permissions, Master Bot custom flow builder (`/admin/builder`), Master Bot live simulator (`/admin/simulator`), ticket management, ads, force-join locks, broadcasts, orders, and system settings.
- **Rust Bridge (`App\Services\RustEngineClient`):** Authenticated HTTP bridge (`X-Haji-Engine-Secret`) to `haji-engine` `/internal/v1/*` for transactional `dry_run` simulation, broadcast triggers, post-commit cache invalidation, and maintenance tasks.

## Quick Local Commands

```bash
# Install dependencies & prepare SQLite dev DB
cp .env.example .env
composer install
php artisan key:generate
touch database/database.sqlite
php artisan migrate
npm ci && npm run build

# Verify style & tests
php vendor/bin/pint --test
php vendor/bin/phpunit
```

## Cron Schedule

Bot timers (`scheduled_deletions`, `expire-locks`, `daily-stats`) run natively inside `haji-engine`. Laravel's scheduler only manages optional daily database backups (`hajibot:backup` when `HAJIBOT_BACKUP_ENABLED=true`):

```cron
* * * * * cd /path/to/hajibot && php artisan schedule:run >> /dev/null 2>&1
```
