use std::path::PathBuf;

#[derive(Debug, Clone)]
pub struct BotRuntimeConfig {
    pub site_url: String,
    pub storage_root: PathBuf,
    pub master_token: String,
    pub master_username: String,
    pub owner_id: i64,
    pub admin_ids: Vec<i64>,
    pub legacy_prefixes: Vec<String>,
    pub send_batch: i64,
    pub expired_text: String,
    pub default_start_text: String,
    pub default_join_text: String,
    pub default_lefts_text: String,
    pub default_off_text: String,
    pub antispam_test_relaxed: bool,
}

impl Default for BotRuntimeConfig {
    fn default() -> Self {
        Self {
            site_url: "http://localhost".to_string(),
            storage_root: PathBuf::from("../hajibot/storage/app"),
            master_token: String::new(),
            master_username: "hajibot".to_string(),
            owner_id: 0,
            admin_ids: Vec::new(),
            legacy_prefixes: vec![
                "GETFILE".to_string(),
                "dl_".to_string(),
                "get_".to_string(),
            ],
            send_batch: 200,
            expired_text: "⏳ مهلت دسترسی به این رسانه به پایان رسیده است.".to_string(),
            default_start_text: "سلام {NAME} عزیز 👋\n\nبه ربات رسمی <b>حاجی کریتور</b> خوش آمدید.\nبرای دریافت فایل‌ها، بررسی ابزارها یا ارتباط با پشتیبانی از دکمه‌های زیر استفاده کنید.".to_string(),
            default_join_text: "🔐 برای ادامه و دریافت فایل‌ها، ابتدا در کانال‌های زیر عضو شوید و سپس دکمه «✅ عضو شدم» را لمس کنید.".to_string(),
            default_lefts_text: "❗️ {NAME} عزیز، به نظر می‌رسد از کانال {CHANNEL} خارج شده‌اید.\nبرای ادامه دریافت فایل‌ها و استفاده از امکانات ربات، لطفاً مجدداً عضو شوید.".to_string(),
            default_off_text: "🛠 ربات موقتاً جهت به‌روزرسانی و ارتقا در دسترس نیست. لطفاً کمی بعد دوباره امتحان کنید.".to_string(),
            antispam_test_relaxed: false,
        }
    }
}
