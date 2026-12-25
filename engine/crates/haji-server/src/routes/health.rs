use std::sync::atomic::Ordering;
use std::sync::Arc;

use axum::extract::{Query, State};
use axum::http::{HeaderMap, StatusCode};
use axum::Json;
use haji_domain::crypto::constant_time_eq;
use serde::Deserialize;
use serde_json::{json, Value};

use crate::config::ServerConfig;
use crate::state::AppState;

#[derive(Deserialize)]
pub struct HealthQuery {
    pub key: Option<String>,
}

/// Lightweight unauthenticated liveness endpoint for Docker/Kubernetes `HEALTHCHECK`.
/// Exposes zero sensitive metrics, counts, or credentials.
pub async fn health_live(State(state): State<Arc<AppState>>) -> (StatusCode, Json<Value>) {
    if state.repo.db.ping().await.is_err() {
        return (StatusCode::SERVICE_UNAVAILABLE, Json(json!({"ok": false})));
    }
    (StatusCode::OK, Json(json!({"ok": true})))
}

fn extract_health_key<'a>(headers: &'a HeaderMap, q: &'a HealthQuery) -> &'a str {
    if let Some(h) = headers.get("X-Health-Key").and_then(|v| v.to_str().ok()) {
        if !h.is_empty() {
            return h;
        }
    }
    if let Some(auth) = headers.get("Authorization").and_then(|v| v.to_str().ok()) {
        if let Some(bearer) = auth
            .strip_prefix("Bearer ")
            .or_else(|| auth.strip_prefix("bearer "))
        {
            if !bearer.trim().is_empty() {
                return bearer.trim();
            }
        }
    }
    q.key.as_deref().unwrap_or("")
}

pub async fn health_show(
    State(state): State<Arc<AppState>>,
    headers: HeaderMap,
    Query(q): Query<HealthQuery>,
) -> (StatusCode, Json<Value>) {
    let expected = &state.config.install_key;
    if expected.is_empty()
        || (!state.config.is_local_or_testing() && ServerConfig::is_placeholder_secret(expected))
    {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({"ok": false, "error": "forbidden"})),
        );
    }
    let received = extract_health_key(&headers, &q);
    if received.is_empty() || !constant_time_eq(expected, received) {
        return (
            StatusCode::FORBIDDEN,
            Json(json!({"ok": false, "error": "forbidden"})),
        );
    }

    if state.repo.db.ping().await.is_err() {
        return (
            StatusCode::SERVICE_UNAVAILABLE,
            Json(json!({"ok": false, "error": "db_unavailable"})),
        );
    }

    let bc_alive = state.broadcast_alive.load(Ordering::Relaxed);
    let sched_alive = state.scheduler_alive.load(Ordering::Relaxed);
    if !bc_alive || !sched_alive {
        return (
            StatusCode::SERVICE_UNAVAILABLE,
            Json(json!({
                "ok": false,
                "error": "background_worker_stopped",
                "workers": {
                    "broadcast_alive": bc_alive,
                    "scheduler_alive": sched_alive,
                }
            })),
        );
    }

    let Ok(counts) = state.repo.summary_counts().await else {
        return (
            StatusCode::SERVICE_UNAVAILABLE,
            Json(json!({"ok": false, "error": "summary_query_failed"})),
        );
    };

    let sender_last = state
        .repo
        .setting_int("last_cron_sender", 0)
        .await
        .unwrap_or(0);
    let cleaner_last = state
        .repo
        .setting_int("last_cron_cleaner", 0)
        .await
        .unwrap_or(0);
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
            "cron": {
                "sender_last": sender_last,
                "cleaner_last": cleaner_last,
            },
            "counts": counts,
            "cache": state.repo.cache.stats(),
        })),
    )
}
