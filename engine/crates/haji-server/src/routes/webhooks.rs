use std::sync::atomic::Ordering;
use std::sync::Arc;

use axum::body::Bytes;
use axum::extract::{Path, State};
use axum::http::{HeaderMap, StatusCode};
use axum::Json;
use haji_domain::crypto::constant_time_eq;
use haji_infra::telegram::TelegramApi;
use serde_json::{json, Value};
use tracing::{error, warn};

use crate::config::ServerConfig;
use crate::state::AppState;

const MAX_WEBHOOK_BYTES: usize = 1_048_576;

pub async fn master_webhook(
    State(state): State<Arc<AppState>>,
    headers: HeaderMap,
    body: Bytes,
) -> (StatusCode, Json<Value>) {
    if !state.config.is_local_or_testing() {
        // Only require non-placeholder `install_key` when `webhook_secret` was derived from it
        if !state.config.webhook_secret_explicit
            && ServerConfig::is_placeholder_secret(&state.config.install_key)
        {
            return (
                StatusCode::SERVICE_UNAVAILABLE,
                Json(json!({"ok": false, "error": "install_key not configured"})),
            );
        }
        if ServerConfig::is_placeholder_secret(&state.config.webhook_secret) {
            error!("master_webhook rejected: webhook_secret is missing or placeholder in protected environment");
            return (
                StatusCode::SERVICE_UNAVAILABLE,
                Json(json!({"ok": false, "error": "webhook_secret not configured"})),
            );
        }
    }

    if !state.config.webhook_secret.is_empty() {
        let received = headers
            .get("X-Telegram-Bot-Api-Secret-Token")
            .and_then(|v| v.to_str().ok())
            .unwrap_or("");
        if received.is_empty() || !constant_time_eq(&state.config.webhook_secret, received) {
            return (
                StatusCode::FORBIDDEN,
                Json(json!({"ok": false, "error": "forbidden"})),
            );
        }
    }

    if body.len() > MAX_WEBHOOK_BYTES {
        return (
            StatusCode::PAYLOAD_TOO_LARGE,
            Json(json!({"ok": false, "error": "payload too large"})),
        );
    }

    let update = match serde_json::from_slice::<Value>(&body) {
        Ok(v) => v,
        Err(e) => {
            warn!(error = %e, bytes = body.len(), "master_webhook received invalid JSON");
            return (StatusCode::OK, Json(json!({"ok": true})));
        }
    };
    if !update.is_object() {
        return (StatusCode::OK, Json(json!({"ok": true})));
    }

    let update_id = update.get("update_id").and_then(Value::as_i64).unwrap_or(0);
    if update_id > 0
        && !state
            .repo
            .cache
            .mark_update_new("tg_seen_update", update_id)
    {
        return (StatusCode::OK, Json(json!({"ok": true, "duplicate": true})));
    }

    let tg = TelegramApi::new(
        state.transport.clone(),
        state.repo.cache.clone(),
        state.config.bot.master_token.clone(),
        state.config.bot.master_username.clone(),
    );
    state.webhooks_handled.fetch_add(1, Ordering::Relaxed);
    if !state.master_engine.dispatch(&tg, update).await {
        state
            .repo
            .cache
            .unmark_update_seen("tg_seen_update", update_id);
        state.webhook_errors.fetch_add(1, Ordering::Relaxed);
        return (
            StatusCode::SERVICE_UNAVAILABLE,
            Json(json!({"ok": false, "error": "temporary dispatch failure"})),
        );
    }

    (StatusCode::OK, Json(json!({"ok": true})))
}

pub async fn child_webhook(
    State(state): State<Arc<AppState>>,
    Path(uuid): Path<String>,
    headers: HeaderMap,
    body: Bytes,
) -> (StatusCode, Json<Value>) {
    let bot = match state.repo.find_bot_by_uuid(&uuid).await {
        Ok(Some(b)) => b,
        Ok(None) => {
            return (
                StatusCode::NOT_FOUND,
                Json(json!({"ok": false, "error": "bot not found"})),
            );
        }
        Err(e) => {
            state.webhook_errors.fetch_add(1, Ordering::Relaxed);
            error!(uuid = %uuid, error = %e, "child_webhook database error while loading bot");
            return (
                StatusCode::SERVICE_UNAVAILABLE,
                Json(json!({"ok": false, "error": "service unavailable"})),
            );
        }
    };

    if bot.webhook_secret.trim().is_empty() {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({"ok": false, "error": "forbidden"})),
        );
    }

    let received = headers
        .get("X-Telegram-Bot-Api-Secret-Token")
        .and_then(|v| v.to_str().ok())
        .unwrap_or("");
    if received.is_empty() || !constant_time_eq(&bot.webhook_secret, received) {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({"ok": false, "error": "forbidden"})),
        );
    }

    if body.len() > MAX_WEBHOOK_BYTES {
        return (
            StatusCode::PAYLOAD_TOO_LARGE,
            Json(json!({"ok": false, "error": "payload too large"})),
        );
    }

    let update = match serde_json::from_slice::<Value>(&body) {
        Ok(v) => v,
        Err(e) => {
            warn!(bot_id = bot.id, error = %e, bytes = body.len(), "child_webhook received invalid JSON");
            return (StatusCode::OK, Json(json!({"ok": true})));
        }
    };
    if !update.is_object() {
        return (StatusCode::OK, Json(json!({"ok": true})));
    }

    let update_id = update.get("update_id").and_then(Value::as_i64).unwrap_or(0);
    let scope = format!("child_tg_seen:{}", bot.id);
    if update_id > 0 && !state.repo.cache.mark_update_new(&scope, update_id) {
        return (StatusCode::OK, Json(json!({"ok": true, "duplicate": true})));
    }

    let tg = TelegramApi::new(
        state.transport.clone(),
        state.repo.cache.clone(),
        bot.bot_token.clone().unwrap_or_default(),
        bot.username.clone(),
    );
    state.webhooks_handled.fetch_add(1, Ordering::Relaxed);
    if !state.child_engine.dispatch(&bot, &tg, update).await {
        state.repo.cache.unmark_update_seen(&scope, update_id);
        state.webhook_errors.fetch_add(1, Ordering::Relaxed);
        return (
            StatusCode::SERVICE_UNAVAILABLE,
            Json(json!({"ok": false, "error": "temporary dispatch failure"})),
        );
    }

    (StatusCode::OK, Json(json!({"ok": true})))
}
