use std::sync::atomic::{AtomicBool, AtomicU64};
use std::sync::Arc;
use std::time::Instant;

use haji_bot::broadcast::BroadcastWorker;
use haji_bot::child::ChildBotEngine;
use haji_bot::master::MasterBotEngine;
use haji_bot::scheduler::MaintenanceScheduler;
use haji_infra::db::Repository;
use haji_infra::telegram::TelegramTransport;

use crate::config::ServerConfig;

pub struct AppState {
    pub config: ServerConfig,
    pub repo: Repository,
    pub transport: Arc<dyn TelegramTransport>,
    pub child_engine: ChildBotEngine,
    pub master_engine: MasterBotEngine,
    pub broadcast_worker: BroadcastWorker,
    pub scheduler: MaintenanceScheduler,
    pub started_at: Instant,
    pub webhooks_handled: AtomicU64,
    pub webhook_errors: AtomicU64,
    pub broadcast_alive: AtomicBool,
    pub scheduler_alive: AtomicBool,
}
