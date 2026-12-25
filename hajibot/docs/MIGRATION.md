# راهنمای مهاجرت از اسکریپت‌های قدیمی PHP به حاجی کریتور نسخه ۱.۰ بتا (Rust + Laravel 13)

نسخه `v1.0.0-beta` حاجی کریتور جایگزین مستقیم اسکریپت‌های قدیمی PHP-only (پیش از نسخه ۱) است و تمام قراردادهای سازگاری لینک‌ها و داده‌ها را بدون نیاز به تغییر لینک‌های منتشرشده در کانال‌های شما حفظ می‌کند.

---

## سازگاری‌های حفظ‌شده

1. **لینک‌های دانلود قدیمی:**
   در `/start <payload>` موتور Rust، پیشوندهای `GETFILE`، `dl_` و `get_` (و همچنین دستورات `/dl_<code>` و `/get_<code>`) بدون تغییر پشتیبانی می‌شوند.
2. **پسورد فایل‌های قدیمی:**
   پسوردهای plaintext قدیمی (`v1`) و `bcrypt` (`v2`) هم در موتور Rust و هم در دانلود وب Laravel معتبرند و در اولین ورود صحیح یا هنگام اجرای دستور انتقال (`hajibot:import-legacy`) به هش امن `bcrypt` ارتقا می‌یابند.
3. **فرمول پیش‌فرض Secret وب‌هوک:**
   اگر `HAJIBOT_WEBHOOK_SECRET` تنظیم نشده باشد، هر دو سرویس Rust و Laravel کلید را با فرمول یکسان زیر محاسبه می‌کنند:
   `substr(sha256(HAJIBOT_INSTALL_KEY . HAJIBOT_BOT_TOKEN), 0, 24)`.

---

## مراحل انتقال دیتابیس (Idempotent)

دستور `php artisan hajibot:import-legacy` داده‌ها را به‌صورت جریانی (streaming بدون پر کردن RAM) و تکرارپذیر (`firstOrCreate` / `updateOrCreate`) منتقل می‌کند و از SQLite، MySQL و PostgreSQL پشتیبانی می‌کند.

### ۱. اجرای مایگریشن‌های دیتابیس مقصد

```bash
cd hajibot
php artisan migrate --force
```

### ۲. انتقال از نسخه ۲ (SQLite یا MySQL)

```bash
# منبع SQLite نسخه ۲
php artisan hajibot:import-legacy \
  --driver=sqlite \
  --sqlite=/path/to/old-hajibot/storage/database.sqlite \
  --source=v2

# منبع MySQL نسخه ۲
php artisan hajibot:import-legacy \
  --driver=mysql \
  --host=127.0.0.1 \
  --port=3306 \
  --database=old_hajibot_db \
  --username=old_user \
  --password=old_pass \
  --source=v2
```

### ۳. انتقال از جداول نسخه ۱ (`haji` یا `dlfile`)

```bash
php artisan hajibot:import-legacy \
  --driver=mysql \
  --database=old_v1 \
  --username=root \
  --password=pass \
  --source=haji \
  --table=upload
```

---

## چک‌لیست نهایی پس از مهاجرت

1. اطمینان از تنظیم یکسان `APP_KEY`، `HAJIBOT_INSTALL_KEY`، `ENGINE_INTERNAL_SECRET` و اطلاعات دیتابیس در `hajibot/.env`.
2. راه‌اندازی موتور Rust (`haji-engine serve` از طریق Docker Compose یا Systemd) و اطمینان از مسیریابی `/bot/webhook*` به پورت `8088` در Nginx/Caddy.
3. ثبت وب‌هوک ربات پدر روی موتور Rust:
   ```bash
   haji-engine webhook set https://your-domain.example/bot/webhook
   ```
4. بررسی سلامت سیستم:
   ```bash
   curl -H "X-Health-Key: $HAJIBOT_INSTALL_KEY" https://your-domain.example/health
   ```
5. در صورت فعال‌کردن بکاپ خودکار (`HAJIBOT_BACKUP_ENABLED=true`)، ثبت کرون روزانه لاراول (`* * * * * php artisan schedule:run`). سایر وظایف زمان‌بندی (حذف پیام، انقضای قفل، آمار روزانه و ارسال همگانی) به‌صورت بومی داخل `haji-engine` اجرا می‌شوند و نیازی به `queue:work` جداگانه برای برودکست ربات نیست.
6. تست یک لینک قدیمی (`?start=GETFILE...` یا `?start=dl_...`) و ورود به `/admin` برای تایید صحت کامل انتقال.
