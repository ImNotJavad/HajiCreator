<div dir="rtl">

<div align="center">

<img src="docs/social-preview.jpg" alt="حاجی کریتور — پلتفرم ربات‌ساز هیبرید Rust + Laravel 13" width="100%" />

# حاجی کریتور (HajiCreator)

**پلتفرم متن‌باز ربات‌ساز چندرباته تلگرام، آپلودر فایل و بازارچه ربات با معماری هیبرید Rust + Laravel 13**

[![CI](https://github.com/ImNotJavad/HajiCreator/actions/workflows/ci.yml/badge.svg)](https://github.com/ImNotJavad/HajiCreator/actions/workflows/ci.yml)
[![Version: v1.0.0-beta](https://img.shields.io/badge/Version-v1.0.0--beta-f59e0b.svg)](CHANGELOG.md)
[![License: MIT](https://img.shields.io/badge/License-MIT-10b981.svg)](LICENSE)
[![Rust](https://img.shields.io/badge/Rust-1.82%2B-orange.svg)](engine/Cargo.toml)
[![Laravel](https://img.shields.io/badge/Laravel-13-red.svg)](hajibot/composer.json)
[![Built with Antigravity AI](https://img.shields.io/badge/Built%20with-Antigravity%20AI-6366f1.svg)](#شفافیت-توسعه-با-هوش-مصنوعی)

[English Documentation](README.md) • [تصاویر محیط کاربری](#تصاویر-واقعی-رابط-کاربری-obsidian-pro) • [دموی ۶۰ ثانیه‌ای](#دموی-۶۰-ثانیه‌ای-لوکال-بدون-نیاز-به-توکن-تلگرام) • [معماری فنی](hajibot/docs/ARCHITECTURE.md) • [نقشه راه](#نقشه-راه-roadmap) • [سیاست امنیتی](SECURITY.md)

</div>

---

> [!CAUTION]
> **هشدار مهم — نسخه اول بتا (`v1.0.0-beta`) و ریسک‌های احتمالی**
>
> این انتشار **اولین نسخه و نسخه بتا (`v1.0.0-beta.1`)** پروژه HajiCreator است. **لطفاً مراقب باشید: هیچ نرم‌افزاری صددرصد عاری از باگ، خطای غیرمنتظره یا ریسک امنیتی نیست** و پیش از انتشار نسخه پایدار `v1.0.0` ممکن است تغییراتی رخ دهد.
>
> پیش از نصب و استفاده روی سرور واقعی (Production) و کار با کاربران یا تراکنش‌های مالی:
> - **کدها و تنظیمات را شخصاً بررسی و ممیزی کنید** و هرگز صرفاً به تنظیمات پیش‌فرض یا تست‌های خودکار اتکا نکنید.
> - پروژه را ابتدا در یک **محیط آزمایشی (Staging)** به‌طور کامل تست کنید (وب‌هوک‌ها، سطوح دسترسی، درگاه پرداخت، مایگریشن‌ها و بازیابی بکاپ).
> - **اصول امنیتی استقرار را رعایت کنید:** حتماً از HTTPS/TLS (`Caddy`/`Nginx`) استفاده کنید، `APP_ENV=production` و `APP_DEBUG=false` بگذارید، کلیدهای تصادفی قوی (`APP_KEY`، `HAJIBOT_INSTALL_KEY`، `ENGINE_INTERNAL_SECRET`، `HAJIBOT_WEBHOOK_SECRET` و رمز دیتابیس) بسازید، از `ZARINPAL_SANDBOX=false` در درگاه واقعی مطمئن شوید، پورت‌های داخلی را پشت فایروال ببندید و بکاپ منظم بگیرید.
> - این نرم‌افزار تحت **[لایسنس عمومی MIT](LICENSE)** به صورت **«همان‌گونه که هست» (AS IS)** و بدون هیچ‌گونه ضمانت ارائه می‌شود؛ مسئولیت کامل پیکربندی، امنیت و بهره‌برداری بر عهده اپراتور است.

---

## شفافیت توسعه با هوش مصنوعی

پروژه **HajiCreator `v1.0.0-beta`** با هدایت و همکاری **ImNotJavad** و با کمک دستیار هوش مصنوعی **Antigravity (Google DeepMind)** معماری، پیاده‌سازی، امن‌سازی و مستندسازی شده است.

با وجود اجرای مجموعه‌های تست خودکار در Rust و Laravel (`PHPUnit`، `Laravel Pint`، `rustfmt`، `clippy`، بیلد `Vite` و پایپ‌لاین CI روی هر سه دیتابیس **SQLite**، **MySQL 8.4** و **PostgreSQL 16**)، کدهای نوشته‌شده یا اصلاح‌شده با هوش مصنوعی همچنان می‌توانند حاوی خطاهای منطقی یا حالات مرزی پیش‌بینی‌نشده باشند. **بازبینی انسانی، ممیزی امنیتی و تست مرحله‌ای** پیش از استفاده عملیاتی اکیداً توصیه می‌شود.

---

## تصاویر واقعی رابط کاربری (Obsidian Pro)

| صفحه اصلی و قالب‌های آماده (`/`) | استودیوی بصری ساخت ربات و منو (`/studio`) |
| --- | --- |
| ![صفحه اصلی حاجی کریتور](docs/screenshots/home.png) | ![استودیوی ساخت ربات](docs/screenshots/studio.png) |
| **شبیه‌ساز لایو مرورگر (پاسخ زنده Rust `dry_run` + لاگ API)** | **داشبورد ادمین (سلامت موتور Rust + نمودار ۱۴ روزه شمسی)** |
| ![شبیه‌ساز لایو مرورگر](docs/screenshots/simulator.png) | ![داشبورد ادمین حاجی کریتور](docs/screenshots/admin.png) |

---

## معماری هیبرید Rust + Laravel 13

حاجی کریتور مسیرهای پرترافیک و هم‌زمان تلگرام را در **Rust** و پنل وب، استودیوی طراحی، بازارچه و مدیریت را در **Laravel 13** اجرا می‌کند و هر دو سرویس به یک دیتابیس واحد (**SQLite**، **MySQL 8.4** یا **PostgreSQL 16**) متصل‌اند:

- **موتور پرسرعت Rust (`engine/` — باینری `haji-engine`)**:
  - پردازش مستقیم وب‌هوک ربات پدر (`POST /bot/webhook`) و ربات‌های فرزند (`POST /bot/webhook/{uuid}`) پشت Nginx/Caddy بدون درگیر کردن PHP-FPM.
  - مبتنی بر Axum، Tokio، SQLx و کش Lock-Free (`DashMap`) شامل منوهای تو در تو، قفل عضویت اجباری، کپچای تصویری PNG (حروف و اعداد با تم روشن و تیره)، قفل شماره تماس ایران (`+98`)، ضدلینک و مدیریت گروه، چت هوشمند Gemini AI، ارسال همگانی با Keyset Cursor و مدیریت نرخ `429 Retry-After`، و زمان‌بند داخلی حذف پیام، انقضای قفل و آمار روزانه شمسی.
- **پنل وب، استودیو و ادمین Laravel 13 (`hajibot/`)**:
  - رابط کاربری Obsidian Pro (Tailwind CSS v4 + Alpine.js + Vite بدون وابستگی به CDN خارجی).
  - استودیوی بصری ساخت ربات با ۶ قالب آماده، درخت گره‌ها، شبیه‌ساز لایو مرورگر با تراکنش واقعی `dry_run` (RollBack خودکار بدون تغییر دیتابیس)، آپلودر و آرشیو فایل با لینک دانلود امضاشده و QR Code، بازارچه خرید/فروش ربات، اقتصاد سکه و گردونه شانس، درگاه پرداخت زرین‌پال، تیکتینگ و پنل مدیریت با RBAC کامل (`/admin`).

```mermaid
flowchart LR
    TG["Telegram Bot API"] -->|"POST /bot/webhook & /bot/webhook/{uuid}"| EDGE["Nginx / Caddy"]
    USR["کاربران و مدیران"] -->|"HTTPS"| EDGE
    EDGE -->|"مسیر داغ وب‌هوک + /health"| RUST["HajiEngine (Rust / Axum :8088)"]
    EDGE -->|"استودیو، بازارچه و پنل ادمین"| WEB["HajiWeb (Laravel 13 / PHP-FPM :9000)"]
    WEB <-->|"پل داخلی /internal/v1/* (X-Haji-Engine-Secret)"| RUST
    RUST <--> DB[("MySQL 8.4 / PostgreSQL 16 / SQLite")]
    WEB <--> DB
```

---

## امکانات کلیدی

| بخش | قابلیت‌ها |
| --- | --- |
| **استودیو و منوساز چندرباته** | ۶ قالب آماده، درخت منوهای Reply و Inline تو در تو، دستورات `/command` و کلیدواژه، قفل کانال، قفل سکه، قفل رمز، سقف کلیک و تاریخ انقضا روی هر دکمه، خروجی و ورودی Blueprint با مجوز اشتراک‌گذاری، شبیه‌ساز لایو مرورگر با `dry_run` تراکنشی واقعی. |
| **امنیت و مدیریت گروه** | کپچای تصویری PNG (تم روشن و تیره)، قفل شماره تماس (`+98`)، ضدلینک/ضدیوزرنیم/ضدفوروارد گروه، فیلتر کلمات و جایگزینی متن، اخطار تا میوت/بن خودکار، حفاظت SSRF سخت‌گیرانه (فقط پورت‌های 80/443، مسدودسازی CGNAT/NAT64 و IPv4-mapped IPv6، بررسی ریدایرکت‌ها، سقف ۱ مگابایت)، جلوگیری از Path Traversal. |
| **آپلودر و آرشیو فایل** | بسته‌های چندفایلی (دیسک محلی یا کش `file_id` تلگرام)، کاتالوگ وب و دانلود امضاشده، QR Code، تایمر حذف/ویرایش خودکار، رمزگذاری `bcrypt` با ارتقای خودکار پسوردهای قدیمی. |
| **هوش مصنوعی و یکپارچه‌سازی** | گره چت Google Gemini (کلید سرور یا کلید رمزنگاری‌شده اختصاصی هر ربات با `APP_KEY`)، خوراک RSS/XML، اتصال به APIهای JSON خارجی، دیتابیس کلید-مقدار اختصاصی (`{GETDB_KEY}`)، نمودار PNG آمار، جستجوی کانال عمومی تلگرام. |
| **اقتصاد سکه و بازارچه** | کیف پول سکه، انتقال بین کاربران، پاداش زیرمجموعه‌گیری، گردونه شانس متعادل‌شده (`EV < هزینه` + سقف روزانه)، درگاه زرین‌پال و بررسی فیش (درگاه `sandbox` خارج از `local`/`testing` مسدود است)، انتقال مالکیت ربات با پاک‌سازی خودکار توکن، کلید AI و چرخش `webhook_secret`. |
| **عملیات و پایش** | ارسال همگانی Keyset Cursor برای ربات پدر و فرزند با نوار پیشرفت زنده، زمان‌بند بومی Rust، اندپوینت `/health/live` و `/health` احراز هویت‌شده، لاگ JSON ساختاریافته (`LOG_FORMAT=json`) و خاموشی ایمن `SIGTERM`. |

---

## دموی ۶۰ ثانیه‌ای لوکال (بدون نیاز به توکن تلگرام)

برای تست فوری استودیو، شبیه‌ساز لایو مرورگر، بازارچه و داشبورد ادمین روی سیستم محلی بدون ساخت ربات در `@BotFather`، می‌توانید از `DemoSeeder` استفاده کنید (این Seeder به‌صورت امن فقط در محیط `local`/`testing` اجرا می‌شود):

```bash
# ۱. راه‌اندازی پنل لاراول و داده‌های دمو روی SQLite
cd hajibot
cp .env.example .env
composer install
php artisan key:generate
touch database/database.sqlite
php artisan migrate
php artisan db:seed --class=DemoSeeder   # یا از ریشه پروژه: make demo
npm ci && npm run build
php artisan serve

# ۲. اجرای موتور Rust در ترمینال دوم (برای پاسخ زنده شبیه‌ساز مرورگر)
cd engine
cargo run --bin haji-engine -- serve
```

سپس در `http://127.0.0.1:8000/login` با حساب آزمایشی محلی (`demo@hajicreator.local` / `demo123456`) وارد شوید و مسیرهای `/studio`، `/studio/bots/1/simulator`، `/marketplace` و `/admin` را بررسی کنید.

---

## راه‌اندازی پروداکشن با Docker Compose و GHCR

ساختار داکر به‌صورت Multi-Stage هم باینری Rust و هم دارایی‌های Vite را داخل ایمیج بیلد می‌کند، هنگام بوت مایگریشن‌ها را خودکار اجرا می‌کند و مجوز فایل‌های `shared_storage` را با UID مشترک `www-data` هم‌تراز نگه می‌دارد. روی تگ‌های انتشار (`v*`)، ایمیج‌های آماده نیز از طریق `.github/workflows/docker-publish.yml` در GitHub Container Registry منتشر می‌شوند:
- `ghcr.io/imnotjavad/hajicreator-engine`
- `ghcr.io/imnotjavad/hajicreator-web`

```bash
# ۱. دریافت سورس و ساخت فایل محیطی پروداکشن
git clone https://github.com/ImNotJavad/HajiCreator.git
cd HajiCreator
cp hajibot/.env.production.example hajibot/.env

# ۲. تولید کلیدهای تصادفی و ویرایش hajibot/.env
# مقادیر APP_KEY، APP_URL، DB_PASSWORD، MYSQL_ROOT_PASSWORD،
# HAJIBOT_BOT_TOKEN، HAJIBOT_OWNER_ID، HAJIBOT_INSTALL_KEY، HAJIBOT_WEBHOOK_SECRET و ENGINE_INTERNAL_SECRET را تنظیم کنید
openssl rand -hex 32

# ۳. بالا آوردن کامل سرویس‌ها (Nginx + Rust Engine + Laravel Web + MySQL 8.4)
docker compose --env-file hajibot/.env -f deploy/docker-compose.yml up -d --build

# ۴. ثبت وب‌هوک ربات پدر روی موتور Rust
docker compose --env-file hajibot/.env -f deploy/docker-compose.yml exec haji-engine \
  haji-engine webhook set https://your-domain.example/bot/webhook
```

### استفاده از PostgreSQL 16 به‌جای MySQL

در `hajibot/.env` مقادیر `DB_CONNECTION=pgsql`، `DB_HOST=postgres` و `DB_PORT=5432` را تنظیم کنید و با فایل override پستگرس اجرا کنید (سرویس MySQL به‌صورت کامل غیرفعال می‌شود و نیازی به `MYSQL_ROOT_PASSWORD` نیست):

```bash
docker compose --env-file hajibot/.env -f deploy/docker-compose.yml -f deploy/docker-compose.postgres.yml up -d --build
```

> برای فعال‌سازی HTTPS خودکار (الزامی برای وب‌هوک تلگرام)، از نمونه [`deploy/Caddyfile.example`](deploy/Caddyfile.example) یا Certbot/Cloudflare پیش از پورت ۸۰ استفاده کنید.

---

## متغیرهای محیطی ضروری

| متغیر | توضیح |
| --- | --- |
| `APP_KEY` / `APP_PREVIOUS_KEYS` | کلید رمزنگاری ۳۲ بایتی لاراول (مشترک با Rust برای رمزگشایی توکن ربات‌های فرزند و کلید اختصاصی AI). |
| `DB_CONNECTION` / `DB_*` | پشتیبانی از `sqlite`، `mysql` و `pgsql` در هر دو لایه Rust و Laravel. |
| `HAJIBOT_BOT_TOKEN` | توکن ربات پدر از `@BotFather`. |
| `HAJIBOT_OWNER_ID` | شناسه عددی تلگرام مالک اصلی پلتفرم (نقش `owner`). |
| `HAJIBOT_ADMIN_IDS` | شناسه‌های عددی ادمین‌های همکار با جداکننده کاما (نقش `admin`، هرگز `owner` نمی‌دهد). |
| `HAJIBOT_INSTALL_KEY` | کلید تصادفی قوی برای محافظت از `/health` و مشتق‌سازی سکرت پیش‌فرض وب‌هوک. |
| `APP_TIMEZONE` | روی `UTC` نگه دارید تا Rust و Laravel زمان دیتابیس یکسان داشته باشند (نمایش شمسی و بکاپ خودکار به `Asia/Tehran` تبدیل می‌شود). |
| `ENGINE_INTERNAL_SECRET` | سکرت مشترک (`X-Haji-Engine-Secret`) برای احراز هویت پل داخلی `/internal/v1/*`. |
| `TRUSTED_PROXIES` | IP یا CIDR صریح پروکسی معکوس (Nginx/Caddy/Cloudflare) جهت تشخیص صحیح IP کاربر و HTTPS. |
| `HAJIBOT_PAYMENT_DRIVER` | `zarinpal`، `disabled` یا `sandbox` (درگاه `sandbox` خارج از محیط `local`/`testing` خودکار مسدود می‌شود). |
| `GEMINI_API_KEY` | کلید اختیاری سراسری Google Gemini برای گره‌های هوش مصنوعی. |
| `LOG_FORMAT` | `pretty` برای محیط توسعه و `json` برای لاگ ساختاریافته پروداکشن در `haji-engine`. |

---

## استقرار مستقیم روی سرور لینوکس (Systemd) و تست‌ها

```bash
cd engine
cargo build --release --locked --bin haji-engine
sudo cp target/release/haji-engine /usr/local/bin/haji-engine
sudo cp ../deploy/systemd/haji-engine.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now haji-engine
```

```bash
# اجرای تمام چک‌ها و تست‌ها
make lint
make test
make build
```

---

## نقشه راه (Roadmap)

- [x] هسته هیبرید Rust (`haji-engine`) + Laravel 13، استودیوی بصری، شبیه‌ساز لایو `dry_run`، بازارچه و پنل ادمین RBAC
- [x] تأیید CI روی سه دیتابیس SQLite، MySQL 8.4 و PostgreSQL 16 + ورک‌فلو انتشار ایمیج Docker روی `ghcr.io`
- [x] دموی محلی ۶۰ ثانیه‌ای (`DemoSeeder`) و مستندات کامل دو‌زبانه با اسکرین‌شات‌های واقعی
- [ ] سوییچ دو‌زبانه فارسی/انگلیسی در رابط کاربری وب و پنل ادمین
- [ ] درگاه‌های پرداخت بیشتر (Telegram Stars و رابط پلاگین‌پذیر درگاه پرداخت)
- [ ] خروجی متریک‌های Prometheus (`/metrics`) و تست دود خودکار Docker Compose در CI
- [ ] ممیزی امنیتی جامعه و انتشار نسخه پایدار `v1.0.0`

---

## مشارکت، امنیت و مجوز عمومی انتشار

- برای مشارکت به [CONTRIBUTING.md](CONTRIBUTING.md) و [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md) مراجعه کنید.
- گزارش آسیب‌پذیری‌های امنیتی را به‌صورت خصوصی مطابق [SECURITY.md](SECURITY.md) ارسال کنید.
- این پروژه تحت مجوز عمومی و آزاد **[MIT License](LICENSE)** منتشر شده است.

</div>
