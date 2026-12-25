use std::sync::atomic::Ordering;
use std::sync::Arc;
use std::time::Instant;

use axum::extract::{Path, Query, State};
use axum::http::{HeaderMap, StatusCode};
use axum::Json;
use haji_bot::child::ChildBotEngine;
use haji_bot::master::MasterBotEngine;
use haji_domain::crypto::constant_time_eq;
use haji_domain::models::{BotMember, User};
use haji_infra::telegram::sandbox::{SandboxTelegramTransport, TracingTelegramTransport};
use haji_infra::telegram::TelegramApi;
use serde::Deserialize;
use serde_json::{json, Value};
use tracing::error;

use crate::config::ServerConfig;
use crate::state::AppState;

fn verify_internal_auth(state: &AppState, headers: &HeaderMap) -> bool {
    let expected = &state.config.internal_secret;
    if expected.is_empty() {
        return false;
    }
    if !state.config.is_local_or_testing() && ServerConfig::is_placeholder_secret(expected) {
        return false;
    }
    let received = headers
        .get("X-Haji-Engine-Secret")
        .and_then(|v| v.to_str().ok())
        .unwrap_or("");
    !received.is_empty() && constant_time_eq(expected, received)
}

fn serialize_member_state(m: BotMember) -> Value {
    json!({
        "id": m.id,
        "coins": m.coins,
        "score": m.score,
        "step": m.step,
        "current_menu_id": m.current_menu_id,
        "phone_verified_at": m.phone_verified_at.map(|d| d.to_rfc3339()),
        "captcha_verified_at": m.captcha_verified_at.map(|d| d.to_rfc3339()),
        "wallet_address": m.wallet_address,
        "warns_count": m.warns_count,
        "is_banned": m.is_banned,
        "referrals_count": m.referrals_count,
    })
}

fn serialize_user_state(u: User) -> Value {
    json!({
        "id": u.id,
        "telegram_id": u.telegram_id,
        "role": u.role,
        "step": u.step,
        "step_payload": u.step_payload,
        "is_banned": u.is_banned,
        "violations": u.violations,
        "coins": u.coins,
    })
}

#[derive(Deserialize)]
pub struct SimulateChildRequest {
    pub mode: String,
    pub fake_join: Option<String>,
    pub update: Value,
    pub actor_tg_id: i64,
    pub dry_run: Option<bool>,
}

pub async fn simulate_child(
    State(state): State<Arc<AppState>>,
    Path(bot_id): Path<i64>,
    headers: HeaderMap,
    Json(req): Json<SimulateChildRequest>,
) -> (StatusCode, Json<Value>) {
    if !verify_internal_auth(&state, &headers) {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({"ok": false, "error": "forbidden"})),
        );
    }

    let dry_run = req.dry_run.unwrap_or(false);
    let started = Instant::now();

    if dry_run {
        let tx_db = match state.repo.db.begin_scoped().await {
            Ok(d) => d,
            Err(e) => {
                error!(bot_id, error = %e, "simulate_child failed to open dry_run transaction");
                return (
                    StatusCode::INTERNAL_SERVER_ERROR,
                    Json(json!({"ok": false, "error": "simulation failed"})),
                );
            }
        };
        let tx_repo = state.repo.with_db_isolated_cache(tx_db);
        let bot = match tx_repo.find_bot_by_id(bot_id).await {
            Ok(Some(b)) => b,
            Ok(None) => {
                let _ = tx_repo.db.rollback_scoped().await;
                return (
                    StatusCode::NOT_FOUND,
                    Json(json!({"ok": false, "error": "bot not found"})),
                );
            }
            Err(e) => {
                let _ = tx_repo.db.rollback_scoped().await;
                error!(bot_id, error = %e, "simulate_child failed to load bot in transaction");
                return (
                    StatusCode::INTERNAL_SERVER_ERROR,
                    Json(json!({"ok": false, "error": "simulation failed"})),
                );
            }
        };

        let engine = ChildBotEngine::new(
            tx_repo.clone(),
            state.child_engine.config.clone(),
            state.child_engine.feeds.clone(),
            state.child_engine.ai.clone(),
        );
        let calls = if req.mode == "live" {
            let tracer = Arc::new(TracingTelegramTransport::new(state.transport.clone()));
            let tg = TelegramApi::new(
                tracer.clone(),
                tx_repo.cache.clone(),
                bot.bot_token.clone().unwrap_or_default(),
                bot.username.clone(),
            );
            engine.dispatch(&bot, &tg, req.update).await;
            tracer.take_calls()
        } else {
            let status = req.fake_join.unwrap_or_else(|| "member".to_string());
            let sbx = Arc::new(SandboxTelegramTransport::new(status, bot.username.clone()));
            let tg = TelegramApi::new(
                sbx.clone(),
                tx_repo.cache.clone(),
                bot.bot_token.clone().unwrap_or_default(),
                bot.username.clone(),
            );
            engine.dispatch(&bot, &tg, req.update).await;
            sbx.take_calls()
        };

        let member = tx_repo
            .find_member(bot.id, req.actor_tg_id)
            .await
            .ok()
            .flatten();
        let _ = tx_repo.db.rollback_scoped().await;

        return (
            StatusCode::OK,
            Json(json!({
                "ok": true,
                "mode": req.mode,
                "dry_run": true,
                "duration_ms": started.elapsed().as_millis() as u64,
                "calls": calls,
                "member_state": member.map(serialize_member_state),
            })),
        );
    }

    let bot = match state.repo.find_bot_by_id(bot_id).await {
        Ok(Some(b)) => b,
        Ok(None) => {
            return (
                StatusCode::NOT_FOUND,
                Json(json!({"ok": false, "error": "bot not found"})),
            );
        }
        Err(e) => {
            error!(bot_id, error = %e, "simulate_child database error");
            return (
                StatusCode::INTERNAL_SERVER_ERROR,
                Json(json!({"ok": false, "error": "simulation failed"})),
            );
        }
    };

    // Always invalidate cached nodes/locks/rules before simulation so fresh studio edits appear immediately
    state.repo.cache.invalidate_bot(bot.id);

    let calls = if req.mode == "live" {
        let tracer = Arc::new(TracingTelegramTransport::new(state.transport.clone()));
        let tg = TelegramApi::new(
            tracer.clone(),
            state.repo.cache.clone(),
            bot.bot_token.clone().unwrap_or_default(),
            bot.username.clone(),
        );
        state.child_engine.dispatch(&bot, &tg, req.update).await;
        tracer.take_calls()
    } else {
        let status = req.fake_join.unwrap_or_else(|| "member".to_string());
        let sbx = Arc::new(SandboxTelegramTransport::new(status, bot.username.clone()));
        let tg = TelegramApi::new(
            sbx.clone(),
            state.repo.cache.clone(),
            bot.bot_token.clone().unwrap_or_default(),
            bot.username.clone(),
        );
        state.child_engine.dispatch(&bot, &tg, req.update).await;
        sbx.take_calls()
    };

    let duration_ms = started.elapsed().as_millis() as u64;
    let member = state
        .repo
        .find_member(bot.id, req.actor_tg_id)
        .await
        .ok()
        .flatten();

    (
        StatusCode::OK,
        Json(json!({
            "ok": true,
            "mode": req.mode,
            "dry_run": false,
            "duration_ms": duration_ms,
            "calls": calls,
            "member_state": member.map(serialize_member_state),
        })),
    )
}

#[derive(Deserialize)]
pub struct SimulateMasterRequest {
    pub mode: String,
    pub fake_join: Option<String>,
    pub update: Value,
    pub actor_tg_id: i64,
    pub dry_run: Option<bool>,
}

pub async fn simulate_master(
    State(state): State<Arc<AppState>>,
    headers: HeaderMap,
    Json(req): Json<SimulateMasterRequest>,
) -> (StatusCode, Json<Value>) {
    if !verify_internal_auth(&state, &headers) {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({"ok": false, "error": "forbidden"})),
        );
    }

    let dry_run = req.dry_run.unwrap_or(false);
    let started = Instant::now();
    let update_copy = req.update.clone();

    if dry_run {
        let tx_db = match state.repo.db.begin_scoped().await {
            Ok(d) => d,
            Err(e) => {
                error!(error = %e, "simulate_master failed to open dry_run transaction");
                return (
                    StatusCode::INTERNAL_SERVER_ERROR,
                    Json(json!({"ok": false, "error": "simulation failed"})),
                );
            }
        };
        let tx_repo = state.repo.with_db_isolated_cache(tx_db);
        let engine = MasterBotEngine::new(tx_repo.clone(), state.master_engine.config.clone());

        let calls = if req.mode == "live" {
            let tracer = Arc::new(TracingTelegramTransport::new(state.transport.clone()));
            let tg = TelegramApi::new(
                tracer.clone(),
                tx_repo.cache.clone(),
                state.config.bot.master_token.clone(),
                state.config.bot.master_username.clone(),
            );
            engine.dispatch(&tg, req.update).await;
            tracer.take_calls()
        } else {
            let status = req.fake_join.unwrap_or_else(|| "member".to_string());
            let uname = if state.config.bot.master_username.is_empty() {
                "hajibot_sandbox".to_string()
            } else {
                state.config.bot.master_username.clone()
            };
            let sbx = Arc::new(SandboxTelegramTransport::new(status, uname.clone()));
            let tg = TelegramApi::new(
                sbx.clone(),
                tx_repo.cache.clone(),
                state.config.bot.master_token.clone(),
                uname,
            );
            engine.dispatch(&tg, req.update).await;
            sbx.take_calls()
        };

        let user = tx_repo
            .find_user_by_tg_id(req.actor_tg_id)
            .await
            .ok()
            .flatten();
        let _ = tx_repo.db.rollback_scoped().await;

        return (
            StatusCode::OK,
            Json(json!({
                "ok": true,
                "mode": req.mode,
                "dry_run": true,
                "duration_ms": started.elapsed().as_millis() as u64,
                "update": update_copy,
                "calls": calls,
                "user_state": user.map(serialize_user_state),
            })),
        );
    }

    state.repo.cache.invalidate_master();

    let calls = if req.mode == "live" {
        let tracer = Arc::new(TracingTelegramTransport::new(state.transport.clone()));
        let tg = TelegramApi::new(
            tracer.clone(),
            state.repo.cache.clone(),
            state.config.bot.master_token.clone(),
            state.config.bot.master_username.clone(),
        );
        state.master_engine.dispatch(&tg, req.update).await;
        tracer.take_calls()
    } else {
        let status = req.fake_join.unwrap_or_else(|| "member".to_string());
        let uname = if state.config.bot.master_username.is_empty() {
            "hajibot_sandbox".to_string()
        } else {
            state.config.bot.master_username.clone()
        };
        let sbx = Arc::new(SandboxTelegramTransport::new(status, uname.clone()));
        let tg = TelegramApi::new(
            sbx.clone(),
            state.repo.cache.clone(),
            state.config.bot.master_token.clone(),
            uname,
        );
        state.master_engine.dispatch(&tg, req.update).await;
        sbx.take_calls()
    };

    let duration_ms = started.elapsed().as_millis() as u64;
    let user = state
        .repo
        .find_user_by_tg_id(req.actor_tg_id)
        .await
        .ok()
        .flatten();

    (
        StatusCode::OK,
        Json(json!({
            "ok": true,
            "mode": req.mode,
            "dry_run": false,
            "duration_ms": duration_ms,
            "update": update_copy,
            "calls": calls,
            "user_state": user.map(serialize_user_state),
        })),
    )
}

#[derive(Deserialize)]
pub struct TriggerQuery {
    pub sync: Option<bool>,
}

pub async fn trigger_master_broadcast(
    State(state): State<Arc<AppState>>,
    Path(id): Path<i64>,
    Query(q): Query<TriggerQuery>,
    headers: HeaderMap,
) -> (StatusCode, Json<Value>) {
    if !verify_internal_auth(&state, &headers) {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({"ok": false, "error": "forbidden"})),
        );
    }
    if q.sync.unwrap_or(false) {
        if let Err(e) = state.broadcast_worker.process_master_broadcast(id).await {
            error!(broadcast_id = id, error = %e, "trigger_master_broadcast failed");
            return (
                StatusCode::INTERNAL_SERVER_ERROR,
                Json(json!({"ok": false, "error": "broadcast processing failed"})),
            );
        }
        return (StatusCode::OK, Json(json!({"ok": true, "processed": true})));
    }
    state.broadcast_worker.trigger();
    (
        StatusCode::ACCEPTED,
        Json(json!({"ok": true, "queued": true})),
    )
}

pub async fn trigger_child_broadcast(
    State(state): State<Arc<AppState>>,
    Path(id): Path<i64>,
    Query(q): Query<TriggerQuery>,
    headers: HeaderMap,
) -> (StatusCode, Json<Value>) {
    if !verify_internal_auth(&state, &headers) {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({"ok": false, "error": "forbidden"})),
        );
    }
    if q.sync.unwrap_or(false) {
        if let Err(e) = state.broadcast_worker.process_child_broadcast(id).await {
            error!(broadcast_id = id, error = %e, "trigger_child_broadcast failed");
            return (
                StatusCode::INTERNAL_SERVER_ERROR,
                Json(json!({"ok": false, "error": "broadcast processing failed"})),
            );
        }
        return (StatusCode::OK, Json(json!({"ok": true, "processed": true})));
    }
    state.broadcast_worker.trigger();
    (
        StatusCode::ACCEPTED,
        Json(json!({"ok": true, "queued": true})),
    )
}

#[derive(Deserialize)]
pub struct InvalidateRequest {
    pub scope: Option<String>,
    pub bot_id: Option<i64>,
}

pub async fn invalidate_cache(
    State(state): State<Arc<AppState>>,
    headers: HeaderMap,
    Json(req): Json<InvalidateRequest>,
) -> (StatusCode, Json<Value>) {
    if !verify_internal_auth(&state, &headers) {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({"ok": false, "error": "forbidden"})),
        );
    }
    match (req.scope.as_deref(), req.bot_id) {
        (Some("all"), _) => state.repo.cache.invalidate_all(),
        (Some("master"), _) => state.repo.cache.invalidate_master(),
        (Some("bot"), Some(bid)) | (None, Some(bid)) => state.repo.cache.invalidate_bot(bid),
        _ => state.repo.cache.invalidate_all(),
    }
    (StatusCode::OK, Json(json!({"ok": true})))
}

pub async fn run_maintenance(
    State(state): State<Arc<AppState>>,
    Path(task): Path<String>,
    headers: HeaderMap,
) -> (StatusCode, Json<Value>) {
    if !verify_internal_auth(&state, &headers) {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({"ok": false, "error": "forbidden"})),
        );
    }
    match task.as_str() {
        "deletions" => match state.scheduler.run_deletions(200).await {
            Ok((done, total)) => (
                StatusCode::OK,
                Json(json!({"ok": true, "task": "deletions", "done": done, "total": total})),
            ),
            Err(e) => {
                error!(task = "deletions", error = %e, "maintenance task failed");
                (
                    StatusCode::INTERNAL_SERVER_ERROR,
                    Json(json!({"ok": false, "error": "maintenance task failed"})),
                )
            }
        },
        "expire-locks" => match state.scheduler.run_expire_locks().await {
            Ok(expired) => (
                StatusCode::OK,
                Json(json!({"ok": true, "task": "expire-locks", "expired": expired})),
            ),
            Err(e) => {
                error!(task = "expire-locks", error = %e, "maintenance task failed");
                (
                    StatusCode::INTERNAL_SERVER_ERROR,
                    Json(json!({"ok": false, "error": "maintenance task failed"})),
                )
            }
        },
        "daily-stats" => match state.scheduler.run_daily_stats().await {
            Ok((jalali, users, new_users, downloads)) => (
                StatusCode::OK,
                Json(json!({
                    "ok": true,
                    "task": "daily-stats",
                    "date_jalali": jalali,
                    "total_users": users,
                    "new_users": new_users,
                    "total_downloads": downloads,
                })),
            ),
            Err(e) => {
                error!(task = "daily-stats", error = %e, "maintenance task failed");
                (
                    StatusCode::INTERNAL_SERVER_ERROR,
                    Json(json!({"ok": false, "error": "maintenance task failed"})),
                )
            }
        },
        _ => (
            StatusCode::BAD_REQUEST,
            Json(json!({"ok": false, "error": "unknown maintenance task"})),
        ),
    }
}

pub async fn engine_metrics(
    State(state): State<Arc<AppState>>,
    headers: HeaderMap,
) -> (StatusCode, Json<Value>) {
    if !verify_internal_auth(&state, &headers) {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({"ok": false, "error": "forbidden"})),
        );
    }
    let (active_master, active_child) = state.broadcast_worker.active_count();
    (
        StatusCode::OK,
        Json(json!({
            "ok": true,
            "engine": format!("HajiEngine Rust {}", env!("CARGO_PKG_VERSION")),
            "db": state.repo.db.driver_name(),
            "db_pool": state.repo.db.pool_stats(),
            "uptime_secs": state.started_at.elapsed().as_secs(),
            "webhooks_handled": state.webhooks_handled.load(Ordering::Relaxed),
            "webhook_errors": state.webhook_errors.load(Ordering::Relaxed),
            "active_broadcasts": {
                "master": active_master,
                "child": active_child,
            },
            "workers": {
                "broadcast_alive": state.broadcast_alive.load(Ordering::Relaxed),
                "scheduler_alive": state.scheduler_alive.load(Ordering::Relaxed),
            },
            "cache": state.repo.cache.stats(),
        })),
    )
}
