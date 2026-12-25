# معماری فنی حاجی کریتور (HajiCreator v1.0.0-beta — Hybrid Rust + Laravel 13)

## نمای کلی

نسخه اول بتا (`v1.0.0-beta`) حاجی کریتور بر پایه معماری **هیبرید دوفرآیندی با دیتابیس مشترک** طراحی شده است:

1. **موتور بومی Rust (`engine/` — باینری `haji-engine`)**: تمام ترافیک پرتراکم تلگرام (وب‌هوک ربات پدر و ربات‌های فرزند)، ارسال همگانی ناهمزمان، هوش مصنوعی و زمان‌بندهای پس‌زمینه را با کمترین مصرف حافظه و بدون قفل PHP-FPM پردازش می‌کند.
2. **پنل وب و مدیریت Laravel 13 (`hajibot/`)**: وب‌سایت عمومی، استودیو ساخت ربات، بازارچه، اقتصاد سکه، آپلودر وب، مدیریت RBAC و شبیه‌ساز لایو مرورگر را ارائه می‌دهد و از طریق پل احراز هویت‌شده `RustEngineClient` با موتور Rust ارتباط دارد.

```text
                    ┌──────────────────────────────────────────┐
                    │         Nginx / Caddy Reverse Proxy      │
                    └─────────────┬──────────────┬─────────────┘
                                  │              │
       POST /bot/webhook*         │              │  Web UI / Studio / Admin
       GET  /health, /health/live │              │  (/, /studio, /admin, ...)
                                  ▼              ▼
                 ┌────────────────────────┐   ┌──────────────────────────┐
                 │  HajiEngine (Rust:8088)│◄──┤  HajiWeb (Laravel:9000)  │
                 │  - Axum + Tokio        │   │  - Blade + Alpine + Vite │
                 │  - MasterBotEngine     │   │  - RustEngineClient      │
                 │  - ChildBotEngine      │   │  - Domain Services       │
                 │  - BroadcastWorker     │   │  - RBAC & Payments       │
                 │  - Native Scheduler    │   │  - Migrations & Backups  │
                 └───────────┬────────────┘   └────────────┬─────────────┘
                             │                             │
                             ▼                             ▼
                 ┌───────────────────────────────────────────────────────┐
                 │      Shared DB (SQLite / MySQL 8.4 / PostgreSQL 16)   │
                 │      + Shared Storage Volume (/storage/app, www-data) │
                 └───────────────────────────────────────────────────────┘
```

---

## ۱. لایه‌های موتور Rust (`engine/crates/`)

### `haji-domain`
- مدل‌های خالص دامنه (`User`, `ManagedBot`, `BotNode`, `BotMember`, `MediaBundle`, `LockChannel`, `Broadcast`, `BotBroadcast`, `Ticket`, ...).
- تقویم دقیق شمسی (`jalali.rs`) با بررسی سال کبیسه بر پایه رفت‌وبرگشت دقیق میلادی.
- رمزگشایی سازگار با `Illuminate\Encryption\Encrypter` لاراول (`AES-256-CBC` + `HMAC-SHA256` با پشتیبانی از چرخش کلید `APP_PREVIOUS_KEYS`) برای خواندن `managed_bots.bot_token` و `ai_api_key_enc`.
- مولد خالص PNG برای کپچای تصویری (حروف و اعداد با تم روشن و تیره) و نمودار میله‌ای آمار بدون نیاز به وابستگی‌های سیستمی.
- استانداردسازی HTML تلگرام و فرمت متن.

### `haji-infra`
- ریپازیتوری چنددیتابیسه `Repository` مبتنی بر `sqlx::AnyPool` سازگار با **SQLite**، **MySQL 8.4** و **PostgreSQL 16** (با تبدیل خودکار placeholderها و نوع‌های بولی).
- **تراکنش اسکوپ‌شده (`DbTx` / `begin_scoped()` / `rollback_scoped()`):** امکان اجرای کامل یک درخواست شبیه‌ساز درون تراکنش دیتابیس همراه با کش ایزوله (`with_db_isolated_cache`) و Rollback قطعی در حالت `dry_run`.
- کش Lock-Free درون‌حافظه‌ای (`DashMap`) با ابطال آنی از طریق پل داخلی `/internal/v1/cache/invalidate` پس از `DB::afterCommit` در لاراول.
- کلاینت HTTP/2 تلگرام با ماسک‌کردن خودکار توکن، مدیریت خطاهای نویزی و تشخیص `429 Retry-After`.
- سرویس `FeedClient` با محافظت SSRF سخت‌گیرانه (فقط پورت‌های 80/443، مسدودسازی CGNAT و IPv4-mapped IPv6، بررسی DNS، پیروی ایمن تا ۳ ریدایرکت معتبر، سقف ۱ مگابایت).
- کلاینت Gemini Interactions API (`AiClient`) با پشتیبانی از کلید اختصاصی هر ربات.

### `haji-bot`
- **`MasterBotEngine` (`master/`):** پردازش `/start` (به‌همراه لینک‌های `GETFILE` / `dl_` / `get_`)، تحویل فایل با قفل عضویت اجباری/قفل سین/پسورد، لایک و آمار، جستجوی اینلاین، جریان‌های سفارشی پنل، `/weblogin` (صدور OTP)، ثبت تیکت کاربر و **پاسخ/بستن تیکت توسط ادمین‌ها** (`reply|`، `tktclose|` و مرحله `admin_ticket_reply`).
- **`ChildBotEngine` (`child/`):** پردازش کامل ربات‌های ساخته شده در استودیو شامل منوهای تو در تو (Reply/Inline)، قفل کانال/سکه/رمز/سقف کلیک/انقضا روی تک‌تک گره‌ها، کپچا و قفل شماره، مدیریت گروه ضداسپم، دیتابیس KV (`{GETDB_KEY}`), ایردراپ و کیف پول، RSS/API/جستجوی کانال، چت AI و صندوق پشتیبانی.
- **`BroadcastWorker` (`broadcast.rs`):** ارسال همگانی ناهمزمان برای ربات پدر و ربات‌های فرزند با Keyset Cursor (`id > last_user_id` و `id > last_member_id`)، ذخیره منظم پیشرفت، احترام به `429 Retry-After` و جلوگیری از اجرای هم‌زمان تکراری.
- **`Scheduler` (`scheduler.rs`):** اجرای دوره‌ای حذف/ویرایش پیام‌های زمان‌دار (`scheduled_deletions`)، انقضای قفل‌های موقت و ثبت آمار روزانه شمسی همراه با ارسال سیگنال heartbeat به وضعیت سلامت سرور.

### `haji-server`
- سرور Axum با محدودیت هم‌زمانی (`ConcurrencyLimitLayer`)، تایم‌اوت تفکیک‌شده مسیرها (۱۵ ثانیه عمومی، ۶۵ ثانیه داخلی)، خاموشی نرم روی `SIGINT`/`SIGTERM`، لاگ ساختاریافته (`LOG_FORMAT=json`) و حذف خودکار query string از لاگ‌های HTTP.
- مسیرها:
  - `POST /bot/webhook` و `POST /bot/webhook/{uuid}` (تایید `X-Telegram-Bot-Api-Secret-Token` با مقایسه زمان-ثابت؛ در محیط غیرلوکال در صورت خالی بودن secret به‌صورت fail-closed رد می‌شود).
  - `GET /health/live` (بررسی سریع زنده بودن پروسه) و `GET /health` (بررسی عمیق دیتابیس + heartbeat کارگرها با هدر `X-Health-Key` یا `Authorization: Bearer`).
  - `POST /internal/v1/simulate/master`، `POST /internal/v1/simulate/child/{bot_id}`، `POST /internal/v1/broadcasts/*`، `POST /internal/v1/cache/invalidate`، `GET /internal/v1/metrics` و `POST /internal/v1/maintenance/*` (محافظت‌شده با `X-Haji-Engine-Secret` و مسدودشده در لایه Nginx).

---

## ۲. لایه‌های پنل وب Laravel 13 (`hajibot/`)

- **سرویس‌های دامنه (`app/Services/`):**
  - `RustEngineClient`: ارتباط امن با موتور Rust و ابطال خودکار کش پس از commit دیتابیس (`invalidateAfterCommit`).
  - `MultiBotService`: ساخت ربات با اعتبارسنجی توکن (`verifyBotToken` + یکتایی `token_hash`)، قالب‌های آماده، انتقال مالکیت و بازارچه با پاک‌سازی توکن/کلید AI و چرخش `webhook_secret`، و خروجی/ورودی Blueprint با فهرست سفید تنظیمات امن.
  - `CoinEconomyService` و `PaymentGatewayService`: اقتصاد سکه اتمیک (`lockForUpdate`، `debitUpTo`)، گردونه شانس با امید ریاضی کنترل‌شده و سقف روزانه، درگاه زرین‌پال (بدون بازگشت بی‌صدا به سندباکس و مسدودسازی کامل سندباکس در پروداکشن).
  - `MediaManagementService` و `MediaDeliveryService`: مدیریت فایل‌های وب، استریم امن با کنترل Path Traversal، پاک‌سازی فایل دیسک در صورت خطای تراکنش، و ارتقای خودکار پسوردهای plaintext قدیمی به `bcrypt`.
  - `AuthTokenService`: احراز هویت OTP یک‌بارمصرف، ویجت رسمی تلگرام (پنجره زمانی ۳۰۰ ثانیه + کش ضدبازپخش) و تفکیک نقش `owner` از `admin`.
  - `TelegramClient`: کلاینت immutable (`withToken()` با `clone`) و ثبت‌شده به‌صورت `scoped()` در سرویس کانتینر.
- **کنترلرها و امنیت (`app/Http/`):**
  - تفکیک مسیرهای عمومی (`Web/`), پنل مدیریت (`Admin/`) و سلامت (`Bot/HealthController`).
  - اعمال `throttle` روی تمام مسیرهای حساس (ورود، ثبت‌نام، OTP، دانلود، گردونه، انتقال سکه، شبیه‌ساز، خرید بازارچه).
  - بررسی مالکیت و ایزوله‌سازی کامل منابع هر ربات فرزند (عدم دسترسی متقابل به `bundle_id` خصوصی، `lock_channels` و `blueprint_code`).

---

## ۳. قراردادهای امنیتی کلیدی

1. **مقایسه زمان-ثابت:** تمامی بررسی‌های `X-Telegram-Bot-Api-Secret-Token`، `X-Haji-Engine-Secret` و `X-Health-Key` با `subtle::ConstantTimeEq` (در Rust) و `hash_equals` (در PHP) انجام می‌شود.
2. **عدم افشای رازها در لاگ و خروجی:** توکن‌های تلگرام (حتی به شکل URL-encoded) در لاگ‌ها ماسک می‌شوند؛ خطاهای داخلی Rust به پیام‌های عمومی امن نگاشت می‌شوند؛ و خروجی Blueprint کلیدهای رمزنگاری‌شده AI را حذف می‌کند.
3. **پیکربندی Fail-Closed در پروداکشن:** در محیط غیر از `local`/`testing`، مقادیر پیش‌فرض `CHANGE-ME`، سکرت خالی وب‌هوک و درایور پرداخت `sandbox` به‌صورت خودکار رد می‌شوند.
4. **آبشار حذف (Cascade Isolation):** حذف یک ربات فرزند تمامی `lock_channels`، `scheduled_deletions` و `media_bundles` اختصاصی آن را پاک می‌کند تا هیچ قفل ربات فرزندی به ربات پدر نشت نکند.
