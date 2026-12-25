use std::env;
use std::path::{Path, PathBuf};

use haji_bot::config::BotRuntimeConfig;
use haji_domain::crypto::compute_webhook_secret;
use url::Url;

/// Load `.env` early (before tracing init) so `RUST_LOG` and `LOG_FORMAT` are respected.
pub fn load_dotenv() {
    let _ = dotenvy::dotenv();
    if Path::new("../hajibot/.env").exists() {
        let _ = dotenvy::from_path("../hajibot/.env");
    } else if Path::new("hajibot/.env").exists() {
        let _ = dotenvy::from_path("hajibot/.env");
    }
}

#[derive(Debug, Clone)]
pub struct ServerConfig {
    pub bind_addr: String,
    pub database_url: String,
    pub app_env: String,
    pub app_key: Option<String>,
    pub previous_app_keys: Vec<String>,
    pub install_key: String,
    pub webhook_secret: String,
    pub webhook_secret_explicit: bool,
    pub internal_secret: String,
    pub gemini_api_key: String,
    pub ai_default_model: String,
    pub ai_sandbox_mock: bool,
    pub max_concurrency: usize,
    pub log_format: String,
    pub bot: BotRuntimeConfig,
}

impl ServerConfig {
    pub fn from_env() -> Self {
        load_dotenv();

        let app_env = env_str("APP_ENV", "local");
        let app_key = env::var("APP_KEY").ok().filter(|s| !s.trim().is_empty());
        let previous_app_keys: Vec<String> = env::var("APP_PREVIOUS_KEYS")
            .unwrap_or_default()
            .split(',')
            .map(|s| s.trim().to_string())
            .filter(|s| !s.is_empty())
            .collect();

        let install_key = env_str("HAJIBOT_INSTALL_KEY", "CHANGE-ME");
        let master_token = env_str("HAJIBOT_BOT_TOKEN", "");
        let explicit_secret = env::var("HAJIBOT_WEBHOOK_SECRET")
            .ok()
            .filter(|s| !s.trim().is_empty());
        let webhook_secret_explicit = explicit_secret.is_some();
        let webhook_secret =
            compute_webhook_secret(explicit_secret.as_deref(), &install_key, &master_token);

        let internal_secret = env::var("ENGINE_INTERNAL_SECRET")
            .ok()
            .filter(|s| !s.trim().is_empty())
            .unwrap_or_else(|| install_key.clone());

        let database_url = resolve_database_url();
        let storage_root = env::var("HAJIBOT_STORAGE_ROOT")
            .map(PathBuf::from)
            .unwrap_or_else(|_| {
                if Path::new("../hajibot/storage/app").exists() {
                    PathBuf::from("../hajibot/storage/app")
                } else {
                    PathBuf::from("hajibot/storage/app")
                }
            });

        let admin_ids: Vec<i64> = env_str("HAJIBOT_ADMIN_IDS", "")
            .split(',')
            .filter_map(|s| s.trim().parse::<i64>().ok())
            .filter(|&id| id > 0)
            .collect();

        let default_bot = BotRuntimeConfig::default();
        let legacy_prefixes: Vec<String> = env::var("HAJIBOT_LEGACY_PREFIXES")
            .ok()
            .map(|raw| {
                raw.split(',')
                    .map(|s| s.trim().to_string())
                    .filter(|s| !s.is_empty())
                    .collect::<Vec<_>>()
            })
            .filter(|v| !v.is_empty())
            .unwrap_or(default_bot.legacy_prefixes.clone());

        let raw_site_url = env_str("APP_URL", "http://localhost");
        let site_url = sanitize_site_url(&raw_site_url);

        let bot = BotRuntimeConfig {
            site_url,
            storage_root,
            master_token,
            master_username: env_str("HAJIBOT_BOT_USERNAME", "")
                .trim_start_matches('@')
                .to_string(),
            owner_id: env_str("HAJIBOT_OWNER_ID", "0").parse().unwrap_or(0),
            admin_ids,
            legacy_prefixes,
            send_batch: env_str("HAJIBOT_SEND_BATCH", "200")
                .parse::<i64>()
                .unwrap_or(200)
                .clamp(10, 1000),
            expired_text: env_str("HAJIBOT_EXPIRED_TEXT", &default_bot.expired_text),
            default_start_text: env_str(
                "HAJIBOT_DEFAULT_START_TEXT",
                &default_bot.default_start_text,
            ),
            default_join_text: env_str("HAJIBOT_DEFAULT_JOIN_TEXT", &default_bot.default_join_text),
            default_lefts_text: env_str(
                "HAJIBOT_DEFAULT_LEFTS_TEXT",
                &default_bot.default_lefts_text,
            ),
            default_off_text: env_str("HAJIBOT_DEFAULT_OFF_TEXT", &default_bot.default_off_text),
            antispam_test_relaxed: false,
        };

        let max_concurrency = env_str("ENGINE_MAX_CONCURRENCY", "256")
            .parse::<usize>()
            .unwrap_or(256)
            .clamp(8, 4096);

        Self {
            bind_addr: env_str("ENGINE_BIND", "127.0.0.1:8088"),
            database_url,
            app_env,
            app_key,
            previous_app_keys,
            install_key,
            webhook_secret,
            webhook_secret_explicit,
            internal_secret,
            gemini_api_key: env_str("GEMINI_API_KEY", ""),
            ai_default_model: env_str("HAJIBOT_AI_MODEL", "gemini-4-hydrogen"),
            ai_sandbox_mock: env_bool("HAJIBOT_AI_SANDBOX_MOCK", true),
            max_concurrency,
            log_format: env_str("LOG_FORMAT", "pretty").to_lowercase(),
            bot,
        }
    }

    /// Deterministic isolated config for tests (never reads developer `.env` files).
    #[cfg(test)]
    pub fn for_test() -> Self {
        Self {
            bind_addr: "127.0.0.1:0".to_string(),
            database_url: "sqlite::memory:".to_string(),
            app_env: "testing".to_string(),
            app_key: None,
            previous_app_keys: Vec::new(),
            install_key: "test-install-key".to_string(),
            webhook_secret: "master-secret-123".to_string(),
            webhook_secret_explicit: true,
            internal_secret: "test-internal-secret".to_string(),
            gemini_api_key: String::new(),
            ai_default_model: "gemini-4-hydrogen".to_string(),
            ai_sandbox_mock: true,
            max_concurrency: 64,
            log_format: "pretty".to_string(),
            bot: BotRuntimeConfig {
                master_token: "999:TEST_TOKEN".to_string(),
                master_username: "hajibot_test".to_string(),
                antispam_test_relaxed: true,
                ..BotRuntimeConfig::default()
            },
        }
    }

    /// Returns `true` only for `local` or `testing` environments.
    /// Everything else (`production`, `staging`, `qa`, custom) is treated as protected/hardened.
    pub fn is_local_or_testing(&self) -> bool {
        let e = self.app_env.trim().to_ascii_lowercase();
        e == "local" || e == "testing"
    }

    pub fn is_placeholder_secret(val: &str) -> bool {
        let trimmed = val.trim();
        trimmed.is_empty()
            || trimmed.eq_ignore_ascii_case("CHANGE-ME")
            || trimmed.starts_with("CHANGE-ME")
    }
}

fn sanitize_site_url(raw: &str) -> String {
    match Url::parse(raw.trim()) {
        Ok(u) if matches!(u.scheme(), "http" | "https") && u.host_str().is_some() => {
            u.as_str().trim_end_matches('/').to_string()
        }
        _ => "http://localhost".to_string(),
    }
}

fn env_str(key: &str, default: &str) -> String {
    env::var(key)
        .ok()
        .filter(|s| !s.trim().is_empty())
        .unwrap_or_else(|| default.to_string())
}

fn env_bool(key: &str, default: bool) -> bool {
    match env::var(key).ok().as_deref() {
        Some("1") | Some("true") | Some("TRUE") | Some("on") | Some("yes") => true,
        Some("0") | Some("false") | Some("FALSE") | Some("off") | Some("no") => false,
        _ => default,
    }
}

fn build_encoded_db_url(
    scheme: &str,
    host: &str,
    port: &str,
    db: &str,
    user: &str,
    pass: &str,
) -> String {
    let base = format!("{scheme}://{host}:{port}");
    if let Ok(mut u) = Url::parse(&base) {
        let _ = u.set_username(user);
        if !pass.is_empty() {
            let _ = u.set_password(Some(pass));
        }
        u.set_path(&format!("/{}", db.trim_start_matches('/')));
        return u.into();
    }
    if pass.is_empty() {
        format!("{scheme}://{user}@{host}:{port}/{db}")
    } else {
        format!("{scheme}://{user}:{pass}@{host}:{port}/{db}")
    }
}

fn resolve_database_url() -> String {
    if let Ok(url) = env::var("DATABASE_URL") {
        if !url.trim().is_empty() {
            return url;
        }
    }

    let conn = env_str("DB_CONNECTION", "sqlite").to_lowercase();
    match conn.as_str() {
        "mysql" | "mariadb" => {
            let host = env_str("DB_HOST", "127.0.0.1");
            let port = env_str("DB_PORT", "3306");
            let db = env_str("DB_DATABASE", "hajibot");
            let user = env_str("DB_USERNAME", "root");
            let pass = env::var("DB_PASSWORD").unwrap_or_default();
            build_encoded_db_url("mysql", &host, &port, &db, &user, &pass)
        }
        "pgsql" | "postgres" | "postgresql" => {
            let host = env_str("DB_HOST", "127.0.0.1");
            let port = env_str("DB_PORT", "5432");
            let db = env_str("DB_DATABASE", "hajibot");
            let user = env_str("DB_USERNAME", "postgres");
            let pass = env::var("DB_PASSWORD").unwrap_or_default();
            build_encoded_db_url("postgres", &host, &port, &db, &user, &pass)
        }
        _ => {
            let db_file = env::var("DB_DATABASE")
                .ok()
                .filter(|s| !s.trim().is_empty())
                .unwrap_or_else(|| {
                    if Path::new("../hajibot/database/database.sqlite").exists() {
                        "../hajibot/database/database.sqlite".to_string()
                    } else {
                        "hajibot/database/database.sqlite".to_string()
                    }
                });
            format_sqlite_url(&db_file)
        }
    }
}

pub(crate) fn format_sqlite_url(raw: &str) -> String {
    let trimmed = raw.trim();
    if trimmed == ":memory:" {
        return "sqlite::memory:".to_string();
    }
    if trimmed.starts_with("sqlite:") {
        return trimmed.to_string();
    }
    let resolved = if Path::new(trimmed).is_absolute() || Path::new(trimmed).exists() {
        trimmed.to_string()
    } else if Path::new(&format!("../hajibot/{trimmed}")).exists() {
        format!("../hajibot/{trimmed}")
    } else if Path::new(&format!("hajibot/{trimmed}")).exists() {
        format!("hajibot/{trimmed}")
    } else {
        trimmed.to_string()
    };
    format!("sqlite://{resolved}")
}
