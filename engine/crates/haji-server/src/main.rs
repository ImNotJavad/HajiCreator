mod config;
mod routes;
mod state;

use std::net::SocketAddr;
use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::Arc;
use std::time::Instant;

use anyhow::Result;
use clap::{Parser, Subcommand, ValueEnum};
use haji_bot::broadcast::BroadcastWorker;
use haji_bot::child::ChildBotEngine;
use haji_bot::master::MasterBotEngine;
use haji_bot::scheduler::MaintenanceScheduler;
use haji_infra::ai::AiClient;
use haji_infra::cache::EngineCache;
use haji_infra::db::pool::Db;
use haji_infra::db::Repository;
use haji_infra::feeds::FeedClient;
use haji_infra::telegram::http::HttpTelegramTransport;
use haji_infra::telegram::{TelegramApi, TelegramTransport};
use tokio::net::TcpListener;
use tracing::{error, info};
use tracing_subscriber::EnvFilter;

use crate::config::ServerConfig;
use crate::state::AppState;

#[derive(Parser)]
#[command(
    name = "haji-engine",
    version,
    about = "HajiCreator High-Performance Rust Bot Engine"
)]
struct Cli {
    #[command(subcommand)]
    command: Option<Commands>,
}

#[derive(Clone, Copy, Debug, ValueEnum)]
enum WebhookAction {
    Set,
    Info,
    Delete,
}

#[derive(Subcommand)]
enum Commands {
    /// Start the Axum webhook server, async broadcast worker, and maintenance scheduler
    Serve,
    /// Manage Master Bot Telegram webhook
    Webhook {
        /// Action to perform: set | info | delete
        #[arg(value_enum)]
        action: WebhookAction,
        /// HTTPS webhook URL (optional for `set`; defaults to APP_URL/bot/webhook)
        url: Option<String>,
    },
    /// Process due scheduled message deletions/edits once
    RunDeletions {
        #[arg(long, default_value_t = 200)]
        limit: i64,
    },
    /// Expire temporary force-join locks once
    RunExpireLocks,
    /// Record today's Jalali daily stats snapshot once
    RunDailyStats,
}

async fn build_state(
    cfg: ServerConfig,
    transport: Arc<dyn TelegramTransport>,
) -> Result<Arc<AppState>> {
    let db = Db::connect(&cfg.database_url).await?;
    let cache = Arc::new(EngineCache::new());
    let repo = Repository::new(db, cache, cfg.app_key.clone())
        .with_previous_keys(cfg.previous_app_keys.clone());
    let feeds = FeedClient::new();
    let ai = AiClient::new(
        cfg.gemini_api_key.clone(),
        cfg.ai_default_model.clone(),
        cfg.ai_sandbox_mock,
        cfg.app_key.clone(),
    )
    .with_previous_keys(cfg.previous_app_keys.clone());

    let child_engine = ChildBotEngine::new(repo.clone(), cfg.bot.clone(), feeds, ai);
    let master_engine = MasterBotEngine::new(repo.clone(), cfg.bot.clone());
    let broadcast_worker = BroadcastWorker::new(repo.clone(), transport.clone(), cfg.bot.clone());
    let scheduler = MaintenanceScheduler::new(repo.clone(), transport.clone(), cfg.bot.clone());

    Ok(Arc::new(AppState {
        config: cfg,
        repo,
        transport,
        child_engine,
        master_engine,
        broadcast_worker,
        scheduler,
        started_at: Instant::now(),
        webhooks_handled: AtomicU64::new(0),
        webhook_errors: AtomicU64::new(0),
        broadcast_alive: AtomicBool::new(true),
        scheduler_alive: AtomicBool::new(true),
    }))
}

async fn shutdown_signal() {
    let ctrl_c = async {
        let _ = tokio::signal::ctrl_c().await;
    };

    #[cfg(unix)]
    let terminate = async {
        match tokio::signal::unix::signal(tokio::signal::unix::SignalKind::terminate()) {
            Ok(mut sig) => {
                let _ = sig.recv().await;
            }
            Err(_) => std::future::pending::<()>().await,
        }
    };

    #[cfg(not(unix))]
    let terminate = std::future::pending::<()>();

    tokio::select! {
        _ = ctrl_c => {}
        _ = terminate => {}
    }
}

fn init_tracing(log_format: &str) {
    let env_filter =
        EnvFilter::try_from_default_env().unwrap_or_else(|_| EnvFilter::new("info,sqlx=warn"));
    if log_format.eq_ignore_ascii_case("json") {
        tracing_subscriber::fmt()
            .with_env_filter(env_filter)
            .json()
            .init();
    } else {
        tracing_subscriber::fmt().with_env_filter(env_filter).init();
    }
}

#[tokio::main]
async fn main() -> Result<()> {
    // Load `.env` BEFORE initializing tracing so `RUST_LOG` and `LOG_FORMAT` work from `.env`
    config::load_dotenv();
    let cfg = ServerConfig::from_env();
    init_tracing(&cfg.log_format);

    let cli = Cli::parse();
    let transport: Arc<dyn TelegramTransport> = Arc::new(HttpTelegramTransport::new());
    let state = build_state(cfg, transport).await?;

    match cli.command.unwrap_or(Commands::Serve) {
        Commands::Serve => {
            let (shutdown_tx, shutdown_rx) = tokio::sync::watch::channel(false);

            let bc_state = state.clone();
            let bc_rx = shutdown_rx.clone();
            let bc_handle = tokio::spawn(async move {
                bc_state.broadcast_worker.clone().run_forever(bc_rx).await;
                bc_state.broadcast_alive.store(false, Ordering::Relaxed);
            });

            let sched_state = state.clone();
            let sched_handle = tokio::spawn(async move {
                sched_state.scheduler.clone().run_forever(shutdown_rx).await;
                sched_state.scheduler_alive.store(false, Ordering::Relaxed);
            });

            let addr: SocketAddr = state.config.bind_addr.parse()?;
            let app = routes::build_router(state.clone());
            let listener = TcpListener::bind(addr).await?;
            info!(
                bind = %addr,
                db = state.repo.db.driver_name(),
                env = %state.config.app_env,
                max_concurrency = state.config.max_concurrency,
                "HajiEngine Rust Server listening"
            );

            axum::serve(listener, app)
                .with_graceful_shutdown(async move {
                    shutdown_signal().await;
                    info!("Shutdown signal received, stopping background workers...");
                    let _ = shutdown_tx.send(true);
                })
                .await?;

            if let Err(e) = bc_handle.await {
                error!(error = %e, "Broadcast worker task exited with error");
            }
            if let Err(e) = sched_handle.await {
                error!(error = %e, "Scheduler task exited with error");
            }
        }
        Commands::Webhook { action, url } => {
            let tg = TelegramApi::new(
                state.transport.clone(),
                state.repo.cache.clone(),
                state.config.bot.master_token.clone(),
                state.config.bot.master_username.clone(),
            );
            match action {
                WebhookAction::Set => {
                    let target = url.unwrap_or_else(|| {
                        format!(
                            "{}/bot/webhook",
                            state.config.bot.site_url.trim_end_matches('/')
                        )
                    });
                    let res = tg
                        .set_webhook(&target, Some(&state.config.webhook_secret))
                        .await;
                    println!("{}", serde_json::to_string_pretty(&res)?);
                }
                WebhookAction::Delete => {
                    let res = tg.delete_webhook().await;
                    println!("{}", serde_json::to_string_pretty(&res)?);
                }
                WebhookAction::Info => {
                    let info = tg.get_webhook_info().await;
                    println!("{}", serde_json::to_string_pretty(&info)?);
                }
            }
        }
        Commands::RunDeletions { limit } => {
            let (done, total) = state.scheduler.run_deletions(limit).await?;
            println!("timers: processed {done}/{total}");
        }
        Commands::RunExpireLocks => {
            let count = state.scheduler.run_expire_locks().await?;
            println!("expired temp locks: {count}");
        }
        Commands::RunDailyStats => {
            let (jalali, users, new_u, dls) = state.scheduler.run_daily_stats().await?;
            println!("daily stats [{jalali}]: users={users}, new={new_u}, downloads={dls}");
        }
    }

    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use axum::body::Body;
    use axum::http::{Request, StatusCode};
    use haji_infra::telegram::sandbox::SandboxTelegramTransport;
    use serde_json::json;
    use tower::ServiceExt;

    async fn test_app_with_cfg(
        cfg: ServerConfig,
    ) -> (axum::Router, Arc<AppState>, Arc<SandboxTelegramTransport>) {
        let sbx = Arc::new(SandboxTelegramTransport::new("member", "hajibot_test"));
        let state = build_state(cfg, sbx.clone()).await.unwrap();

        let ddl = [
            "CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, telegram_id INTEGER UNIQUE, name TEXT NOT NULL DEFAULT 'کاربر', telegram_username TEXT, role TEXT NOT NULL DEFAULT 'user', permissions TEXT, step TEXT, step_payload TEXT, is_banned INTEGER NOT NULL DEFAULT 0, ban_until TEXT, flood_until TEXT, violations INTEGER NOT NULL DEFAULT 0, coins INTEGER NOT NULL DEFAULT 50, bot_slots INTEGER NOT NULL DEFAULT 2, joined_jalali TEXT, created_at TEXT, updated_at TEXT)",
            "CREATE TABLE managed_bots (id INTEGER PRIMARY KEY AUTOINCREMENT, uuid TEXT UNIQUE NOT NULL, owner_id INTEGER NOT NULL, name TEXT NOT NULL, username TEXT NOT NULL, bot_token TEXT, webhook_secret TEXT NOT NULL, template_slug TEXT NOT NULL DEFAULT 'blank', is_active INTEGER NOT NULL DEFAULT 1, is_sandbox INTEGER NOT NULL DEFAULT 0, welcome_text TEXT, fallback_text TEXT, settings TEXT, members_count INTEGER NOT NULL DEFAULT 0, last_update_at TEXT, created_at TEXT, updated_at TEXT)",
            "CREATE TABLE bot_nodes (id INTEGER PRIMARY KEY AUTOINCREMENT, bot_id INTEGER NOT NULL, parent_id INTEGER, title TEXT NOT NULL, node_type TEXT NOT NULL DEFAULT 'message', display_mode TEXT NOT NULL DEFAULT 'reply', trigger_value TEXT, response_text TEXT, bundle_id INTEGER, url TEXT, payload_json TEXT, required_channel TEXT, coin_cost INTEGER NOT NULL DEFAULT 0, max_clicks INTEGER, clicks_count INTEGER NOT NULL DEFAULT 0, expires_at TEXT, lock_code TEXT, auto_edit INTEGER NOT NULL DEFAULT 0, row_order INTEGER NOT NULL DEFAULT 0, col_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT, updated_at TEXT)",
            "CREATE TABLE bot_members (id INTEGER PRIMARY KEY AUTOINCREMENT, bot_id INTEGER NOT NULL, user_telegram_id INTEGER NOT NULL, user_id INTEGER, name TEXT NOT NULL DEFAULT 'کاربر', username TEXT, phone TEXT, phone_verified_at TEXT, captcha_verified_at TEXT, wallet_address TEXT, role TEXT NOT NULL DEFAULT 'user', step TEXT, step_payload TEXT, current_menu_id INTEGER, coins INTEGER NOT NULL DEFAULT 0, score INTEGER NOT NULL DEFAULT 0, referrals_count INTEGER NOT NULL DEFAULT 0, referred_by_tg_id INTEGER, is_banned INTEGER NOT NULL DEFAULT 0, violations INTEGER NOT NULL DEFAULT 0, warns_count INTEGER NOT NULL DEFAULT 0, muted_until TEXT, flood_until TEXT, created_at TEXT, updated_at TEXT)",
            "CREATE TABLE lock_channels (id INTEGER PRIMARY KEY AUTOINCREMENT, bot_id INTEGER, channel_identifier TEXT NOT NULL, title TEXT, invite_link TEXT, kind TEXT NOT NULL DEFAULT 'public', is_active INTEGER NOT NULL DEFAULT 1, expires_at TEXT, created_at TEXT, updated_at TEXT)",
            "CREATE TABLE bot_text_rules (id INTEGER PRIMARY KEY AUTOINCREMENT, bot_id INTEGER NOT NULL, rule_type TEXT NOT NULL DEFAULT 'replace', pattern TEXT NOT NULL, replacement TEXT, is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT, updated_at TEXT)",
            "CREATE TABLE media_bundles (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT UNIQUE NOT NULL, title TEXT, caption TEXT, password TEXT, max_downloads INTEGER NOT NULL DEFAULT 0, downloads_count INTEGER NOT NULL DEFAULT 0, likes_count INTEGER NOT NULL DEFAULT 0, dislikes_count INTEGER NOT NULL DEFAULT 0, is_public INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1, bot_id INTEGER, created_at TEXT, updated_at TEXT)",
            "CREATE TABLE media_downloads (id INTEGER PRIMARY KEY AUTOINCREMENT, bundle_id INTEGER NOT NULL, user_id INTEGER, source TEXT, created_at TEXT)",
            "CREATE TABLE bot_flows (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, trigger_type TEXT NOT NULL DEFAULT 'button', trigger_value TEXT NOT NULL, response_text TEXT NOT NULL, inline_buttons TEXT, show_in_main_menu INTEGER NOT NULL DEFAULT 0, show_in_bot_commands INTEGER NOT NULL DEFAULT 0, sort_order INTEGER NOT NULL DEFAULT 0, is_active INTEGER NOT NULL DEFAULT 1, created_at TEXT, updated_at TEXT)",
            "CREATE TABLE bot_settings (\"key\" TEXT PRIMARY KEY, value TEXT, updated_at TEXT)",
            "CREATE TABLE tickets (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, subject TEXT, status TEXT NOT NULL DEFAULT 'open', channel TEXT NOT NULL DEFAULT 'telegram', created_at TEXT, updated_at TEXT)",
            "CREATE TABLE scheduled_deletions (id INTEGER PRIMARY KEY AUTOINCREMENT, bot_id INTEGER, chat_id INTEGER NOT NULL, message_id INTEGER NOT NULL, action TEXT NOT NULL DEFAULT 'delete', due_at TEXT NOT NULL, created_at TEXT)",
            "CREATE TABLE daily_stats (date_jalali TEXT PRIMARY KEY, date_gregorian TEXT NOT NULL, total_users INTEGER NOT NULL DEFAULT 0, new_users INTEGER NOT NULL DEFAULT 0, total_downloads INTEGER NOT NULL DEFAULT 0, unique_downloads INTEGER NOT NULL DEFAULT 0, created_at TEXT, updated_at TEXT)",
        ];
        for s in ddl {
            state.repo.db.execute(s, vec![]).await.unwrap();
        }
        state
            .repo
            .db
            .execute(
                "INSERT INTO users (id, telegram_id, name, role) VALUES (1, 1001, 'Owner', 'owner')",
                vec![],
            )
            .await
            .unwrap();
        state
            .repo
            .db
            .execute(
                "INSERT INTO managed_bots (id, uuid, owner_id, name, username, bot_token, webhook_secret, is_active, welcome_text, settings) VALUES (1, 'uuid-abc', 1, 'DemoBot', 'demo_bot', '111:AAA', 'child-sec-1', 1, 'سلام {NAME}', '{\"coin_welcome\": 25}')",
                vec![],
            )
            .await
            .unwrap();

        let router = routes::build_router(state.clone());
        (router, state, sbx)
    }

    async fn test_app() -> (axum::Router, Arc<AppState>, Arc<SandboxTelegramTransport>) {
        test_app_with_cfg(ServerConfig::for_test()).await
    }

    #[tokio::test]
    async fn webhook_security_dedup_health_and_internal_simulator_work() {
        let (app, state, _sbx) = test_app().await;

        // 0. Liveness probe succeeds without auth and exposes no counts
        let live = app
            .clone()
            .oneshot(
                Request::builder()
                    .uri("/health/live")
                    .body(Body::empty())
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(live.status(), StatusCode::OK);
        let lb = axum::body::to_bytes(live.into_body(), 4096).await.unwrap();
        let lj: serde_json::Value = serde_json::from_slice(&lb).unwrap();
        assert_eq!(lj, json!({"ok": true}));

        // 1. Wrong webhook secret -> 403
        let resp = app
            .clone()
            .oneshot(
                Request::builder()
                    .method("POST")
                    .uri("/bot/webhook/uuid-abc")
                    .header("X-Telegram-Bot-Api-Secret-Token", "wrong")
                    .body(Body::from("{}"))
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(resp.status(), StatusCode::FORBIDDEN);

        // 2. Valid webhook + dedup on duplicate update_id
        let payload = json!({
            "update_id": 4242,
            "message": {
                "message_id": 1,
                "from": {"id": 9001, "first_name": "Sara"},
                "chat": {"id": 9001, "type": "private"},
                "text": "/start"
            }
        })
        .to_string();

        let r1 = app
            .clone()
            .oneshot(
                Request::builder()
                    .method("POST")
                    .uri("/bot/webhook/uuid-abc")
                    .header("X-Telegram-Bot-Api-Secret-Token", "child-sec-1")
                    .body(Body::from(payload.clone()))
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(r1.status(), StatusCode::OK);

        let r2 = app
            .clone()
            .oneshot(
                Request::builder()
                    .method("POST")
                    .uri("/bot/webhook/uuid-abc")
                    .header("X-Telegram-Bot-Api-Secret-Token", "child-sec-1")
                    .body(Body::from(payload))
                    .unwrap(),
            )
            .await
            .unwrap();
        let b2 = axum::body::to_bytes(r2.into_body(), 4096).await.unwrap();
        let j2: serde_json::Value = serde_json::from_slice(&b2).unwrap();
        assert_eq!(j2["duplicate"], json!(true));

        // 3. Health check enforces install_key via header or query
        let h_bad = app
            .clone()
            .oneshot(
                Request::builder()
                    .uri("/health?key=wrong")
                    .body(Body::empty())
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(h_bad.status(), StatusCode::FORBIDDEN);

        let h_ok = app
            .clone()
            .oneshot(
                Request::builder()
                    .uri("/health")
                    .header("X-Health-Key", "test-install-key")
                    .body(Body::empty())
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(h_ok.status(), StatusCode::OK);

        // 4. Dry-run simulator rolls back member creation completely while returning simulated state!
        let dry_req = json!({
            "mode": "sandbox",
            "fake_join": "member",
            "actor_tg_id": 777666,
            "dry_run": true,
            "update": {
                "update_id": 1,
                "message": {
                    "message_id": 5,
                    "from": {"id": 777666, "first_name": "GhostSim"},
                    "chat": {"id": 777666, "type": "private"},
                    "text": "/start"
                }
            }
        })
        .to_string();
        let dry = app
            .clone()
            .oneshot(
                Request::builder()
                    .method("POST")
                    .uri("/internal/v1/simulate/child/1")
                    .header("Content-Type", "application/json")
                    .header("X-Haji-Engine-Secret", "test-internal-secret")
                    .body(Body::from(dry_req))
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(dry.status(), StatusCode::OK);
        let db_body = axum::body::to_bytes(dry.into_body(), 16384).await.unwrap();
        let dj: serde_json::Value = serde_json::from_slice(&db_body).unwrap();
        assert_eq!(dj["ok"], json!(true));
        assert_eq!(dj["dry_run"], json!(true));
        assert_eq!(dj["member_state"]["coins"], json!(25));
        assert!(
            state.repo.find_member(1, 777666).await.unwrap().is_none(),
            "dry_run simulation must roll back DB writes"
        );

        // 5. Normal (non-dry-run) simulator persists member
        let sim_req = json!({
            "mode": "sandbox",
            "fake_join": "member",
            "actor_tg_id": 999888,
            "update": {
                "update_id": 1,
                "message": {
                    "message_id": 5,
                    "from": {"id": 999888, "first_name": "SimUser"},
                    "chat": {"id": 999888, "type": "private"},
                    "text": "/start"
                }
            }
        })
        .to_string();

        let sim = app
            .clone()
            .oneshot(
                Request::builder()
                    .method("POST")
                    .uri("/internal/v1/simulate/child/1")
                    .header("Content-Type", "application/json")
                    .header("X-Haji-Engine-Secret", "test-internal-secret")
                    .body(Body::from(sim_req))
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(sim.status(), StatusCode::OK);
        let sb = axum::body::to_bytes(sim.into_body(), 16384).await.unwrap();
        let sj: serde_json::Value = serde_json::from_slice(&sb).unwrap();
        assert_eq!(sj["ok"], json!(true));
        assert!(!sj["calls"].as_array().unwrap().is_empty());
        assert!(state.repo.find_member(1, 999888).await.unwrap().is_some());
    }

    #[tokio::test]
    async fn protected_env_rejects_placeholder_and_empty_secrets() {
        let mut cfg = ServerConfig::for_test();
        cfg.app_env = "staging".to_string(); // non-local/testing must be protected!
        cfg.install_key = "CHANGE-ME".to_string();
        cfg.internal_secret = "CHANGE-ME".to_string();
        cfg.webhook_secret = String::new();

        let (app, _state, _sbx) = test_app_with_cfg(cfg).await;

        // Master webhook -> 503
        let w = app
            .clone()
            .oneshot(
                Request::builder()
                    .method("POST")
                    .uri("/bot/webhook")
                    .body(Body::from("{}"))
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(w.status(), StatusCode::SERVICE_UNAVAILABLE);

        // Internal metrics with CHANGE-ME -> 403
        let m = app
            .clone()
            .oneshot(
                Request::builder()
                    .uri("/internal/v1/metrics")
                    .header("X-Haji-Engine-Secret", "CHANGE-ME")
                    .body(Body::empty())
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(m.status(), StatusCode::FORBIDDEN);

        // Health with CHANGE-ME -> 403
        let h = app
            .clone()
            .oneshot(
                Request::builder()
                    .uri("/health?key=CHANGE-ME")
                    .body(Body::empty())
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(h.status(), StatusCode::FORBIDDEN);
    }

    #[tokio::test]
    async fn explicit_webhook_secret_works_even_with_placeholder_install_key_and_sqlite_memory_url()
    {
        assert_eq!(config::format_sqlite_url(":memory:"), "sqlite::memory:");
        assert_eq!(
            config::format_sqlite_url("sqlite::memory:"),
            "sqlite::memory:"
        );

        let mut cfg = ServerConfig::for_test();
        cfg.app_env = "production".to_string();
        cfg.install_key = "CHANGE-ME".to_string();
        cfg.webhook_secret = "super-strong-explicit-secret".to_string();
        cfg.webhook_secret_explicit = true;

        let (app, _state, _sbx) = test_app_with_cfg(cfg).await;

        let w = app
            .clone()
            .oneshot(
                Request::builder()
                    .method("POST")
                    .uri("/bot/webhook")
                    .header(
                        "X-Telegram-Bot-Api-Secret-Token",
                        "super-strong-explicit-secret",
                    )
                    .body(Body::from("{}"))
                    .unwrap(),
            )
            .await
            .unwrap();
        assert_eq!(w.status(), StatusCode::OK);
    }
}
