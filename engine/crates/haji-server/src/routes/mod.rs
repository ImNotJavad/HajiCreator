pub mod health;
pub mod internal;
pub mod webhooks;

use std::sync::Arc;
use std::time::Duration;

use axum::extract::DefaultBodyLimit;
use axum::http::{Request, StatusCode};
use axum::routing::{get, post};
use axum::Router;
use tower::limit::ConcurrencyLimitLayer;
use tower_http::timeout::TimeoutLayer;
use tower_http::trace::TraceLayer;

use crate::state::AppState;

pub fn build_router(state: Arc<AppState>) -> Router {
    let max_concurrency = state.config.max_concurrency;

    // Fast probes & cache/metrics routes (15s timeout)
    let fast_routes = Router::new()
        .route("/health/live", get(health::health_live))
        .route("/health", get(health::health_show))
        .route(
            "/internal/v1/cache/invalidate",
            post(internal::invalidate_cache),
        )
        .route("/internal/v1/metrics", get(internal::engine_metrics))
        .layer(TimeoutLayer::with_status_code(
            StatusCode::REQUEST_TIMEOUT,
            Duration::from_secs(15),
        ));

    // Webhooks, simulators, sync broadcasts & maintenance tasks (65s timeout)
    let work_routes = Router::new()
        .route("/bot/webhook", post(webhooks::master_webhook))
        .route("/bot/webhook/{uuid}", post(webhooks::child_webhook))
        .route(
            "/internal/v1/simulate/child/{bot_id}",
            post(internal::simulate_child),
        )
        .route(
            "/internal/v1/simulate/master",
            post(internal::simulate_master),
        )
        .route(
            "/internal/v1/broadcasts/master/{id}/trigger",
            post(internal::trigger_master_broadcast),
        )
        .route(
            "/internal/v1/broadcasts/child/{id}/trigger",
            post(internal::trigger_child_broadcast),
        )
        .route(
            "/internal/v1/maintenance/{task}",
            post(internal::run_maintenance),
        )
        .layer(TimeoutLayer::with_status_code(
            StatusCode::REQUEST_TIMEOUT,
            Duration::from_secs(65),
        ));

    // Redact query string from HTTP trace spans so `?key=` secrets never leak into logs
    let trace_layer = TraceLayer::new_for_http().make_span_with(|req: &Request<_>| {
        tracing::info_span!(
            "http_request",
            method = %req.method(),
            path = %req.uri().path(),
        )
    });

    Router::new()
        .merge(fast_routes)
        .merge(work_routes)
        .layer(ConcurrencyLimitLayer::new(max_concurrency))
        .layer(DefaultBodyLimit::max(1_048_576 + 16_384))
        .layer(trace_layer)
        .with_state(state)
}
