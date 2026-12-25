# Security Policy

## Supported Versions

| Version | Supported |
| ------- | --------- |
| `1.0.0-beta` (`v1` Beta — Rust + Laravel Hybrid) | Yes (Beta — best-effort fixes) |
| Legacy pre-v1 PHP-only scripts | No |

> **Beta Security Notice:** `v1.0.0-beta` is the first public-ready beta release (co-developed with Antigravity AI). No software is immune to bugs or vulnerabilities — always audit configuration, restrict network surfaces, and test in staging before production deployment.

## Reporting a Vulnerability

Please **do not** open a public GitHub Issue for security vulnerabilities.

Instead, report suspected vulnerabilities privately using **GitHub Security Advisories** (`Security` -> `Report a vulnerability` on this repository).

Include:
- A clear description of the vulnerability and impact
- Minimal reproduction steps or proof-of-concept
- Affected component (`engine/` Rust crates, `hajibot/` Laravel app, or `deploy/` infrastructure)

We aim to acknowledge reports within **48 hours** and release a coordinated fix promptly.

## Production Hardening Checklist

Before exposing HajiCreator to the public internet, verify all of the following:

1. **Secrets & Environment:**
   - Set `APP_ENV=production` and `APP_DEBUG=false`.
   - Generate a strong `APP_KEY` (`php artisan key:generate`).
   - Set a high-entropy `HAJIBOT_INSTALL_KEY` (never `CHANGE-ME`) and `ENGINE_INTERNAL_SECRET` (32+ random hex bytes).
   - Set `HAJIBOT_WEBHOOK_SECRET` (or rely on the SHA-256 derived secret from a strong `HAJIBOT_INSTALL_KEY`).
   - Never commit `.env` or real Telegram bot tokens to version control.
2. **Network & Edge Proxy:**
   - Terminate TLS (HTTPS) in front of Nginx/Caddy (`SESSION_SECURE_COOKIE=true`, `TRUSTED_PROXIES` configured explicitly).
   - Keep `haji-engine` internal endpoints (`/internal/v1/*`, authenticated via `X-Haji-Engine-Secret`) unreachable from the public internet (`deploy/nginx/default.conf` returns `403` externally).
3. **Payments & Sandbox Controls:**
   - The built-in `sandbox` payment driver is automatically blocked in all non-`local`/`testing` environments (including `production` and `staging`). Configure `HAJIBOT_PAYMENT_DRIVER=zarinpal` with a real merchant ID and `ZARINPAL_SANDBOX=false`, or set `HAJIBOT_PAYMENT_DRIVER=disabled` for manual receipt review only.
4. **Access Control:**
   - Set `HAJIBOT_OWNER_ID` to your numeric Telegram user ID.
   - Use `HAJIBOT_ADMIN_IDS` only for delegated staff admins (note: `HAJIBOT_ADMIN_IDS` grants `admin` role, never `owner` privileges).
