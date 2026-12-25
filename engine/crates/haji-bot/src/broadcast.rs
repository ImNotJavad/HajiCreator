use std::sync::atomic::{AtomicBool, Ordering};
use std::sync::Arc;
use std::time::Duration;

use chrono::Utc;
use dashmap::DashSet;
use haji_domain::telegram::Keyboards;
use haji_infra::db::Repository;
use haji_infra::telegram::{TelegramApi, TelegramTransport};
use serde_json::json;
use tokio::sync::{Notify, Semaphore};
use tracing::{info, warn};

use crate::config::BotRuntimeConfig;

const MAX_CONCURRENT_BROADCASTS: usize = 8;
const MAX_429_RETRIES_PER_MSG: u8 = 3;
const MAX_CONSECUTIVE_MASTER_429: u32 = 5;

fn is_safe_url(u: &str) -> bool {
    let low = u.trim().to_ascii_lowercase();
    low.starts_with("https://") || low.starts_with("http://") || low.starts_with("tg://")
}

/// High-throughput Async Broadcast Engine (replaces PHP `ProcessBroadcastBatch` & synchronous Studio broadcast loop).
/// Uses bounded per-broadcast concurrency, single-flight deduplication, keyset cursor pagination,
/// graceful shutdown awareness, and bounded 429 Retry-After backoff.
#[derive(Clone)]
pub struct BroadcastWorker {
    pub repo: Repository,
    pub transport: Arc<dyn TelegramTransport>,
    pub config: BotRuntimeConfig,
    pub notify: Arc<Notify>,
    pub active_master: Arc<DashSet<i64>>,
    pub active_child: Arc<DashSet<i64>>,
    pub permits: Arc<Semaphore>,
    pub stopping: Arc<AtomicBool>,
}

impl BroadcastWorker {
    pub fn new(
        repo: Repository,
        transport: Arc<dyn TelegramTransport>,
        config: BotRuntimeConfig,
    ) -> Self {
        Self {
            repo,
            transport,
            config,
            notify: Arc::new(Notify::new()),
            active_master: Arc::new(DashSet::new()),
            active_child: Arc::new(DashSet::new()),
            permits: Arc::new(Semaphore::new(MAX_CONCURRENT_BROADCASTS)),
            stopping: Arc::new(AtomicBool::new(false)),
        }
    }

    pub fn trigger(&self) {
        self.notify.notify_one();
    }

    pub fn active_count(&self) -> (usize, usize) {
        (self.active_master.len(), self.active_child.len())
    }

    /// Background Tokio loop waking either immediately on `/internal/v1/broadcasts/*/trigger` or every 5 seconds.
    pub async fn run_forever(self, mut shutdown: tokio::sync::watch::Receiver<bool>) {
        info!(
            "Rust BroadcastWorker started (concurrent single-flight + keyset cursor + 429 guard)"
        );
        loop {
            if *shutdown.borrow() {
                self.stopping.store(true, Ordering::SeqCst);
                info!("BroadcastWorker shutting down gracefully");
                break;
            }
            if let Err(e) = self.spawn_pending().await {
                warn!(error = %e, "broadcast poll failed");
            }
            tokio::select! {
                _ = self.notify.notified() => {}
                _ = tokio::time::sleep(Duration::from_secs(5)) => {}
                _ = shutdown.changed() => {
                    self.stopping.store(true, Ordering::SeqCst);
                    info!("BroadcastWorker shutting down gracefully");
                    break;
                }
            }
        }
    }

    async fn spawn_pending(&self) -> haji_domain::error::DomainResult<()> {
        let master_list = self.repo.fetch_running_master_broadcasts().await?;
        for bc in master_list {
            if self.stopping.load(Ordering::SeqCst) {
                break;
            }
            if !self.active_master.insert(bc.id) {
                continue;
            }
            let worker = self.clone();
            let id = bc.id;
            tokio::spawn(async move {
                let Ok(_permit) = worker.permits.acquire().await else {
                    worker.active_master.remove(&id);
                    return;
                };
                if let Err(e) = worker.process_master_broadcast_inner(id).await {
                    warn!(broadcast_id = id, err = %e, "master broadcast task failed");
                }
                worker.active_master.remove(&id);
            });
        }

        let child_list = self.repo.fetch_pending_child_broadcasts().await?;
        for cbc in child_list {
            if self.stopping.load(Ordering::SeqCst) {
                break;
            }
            if !self.active_child.insert(cbc.id) {
                continue;
            }
            let worker = self.clone();
            let id = cbc.id;
            tokio::spawn(async move {
                let Ok(_permit) = worker.permits.acquire().await else {
                    worker.active_child.remove(&id);
                    return;
                };
                if let Err(e) = worker.process_child_broadcast_inner(id).await {
                    warn!(broadcast_id = id, err = %e, "child broadcast task failed");
                }
                worker.active_child.remove(&id);
            });
        }
        Ok(())
    }

    pub async fn process_master_broadcast(
        &self,
        broadcast_id: i64,
    ) -> haji_domain::error::DomainResult<()> {
        if !self.active_master.insert(broadcast_id) {
            return Ok(());
        }
        let res = self.process_master_broadcast_inner(broadcast_id).await;
        self.active_master.remove(&broadcast_id);
        res
    }

    async fn process_master_broadcast_inner(
        &self,
        broadcast_id: i64,
    ) -> haji_domain::error::DomainResult<()> {
        if !self.repo.claim_master_broadcast(broadcast_id).await? {
            return Ok(());
        }
        let Some(bc) = self.repo.find_master_broadcast(broadcast_id).await? else {
            return Ok(());
        };
        if !matches!(bc.status.as_str(), "pending" | "running") {
            return Ok(());
        }

        // Validate copy/forward metadata before iterating all users
        if matches!(bc.mode.as_str(), "copy" | "forward")
            && (bc.from_chat_id.unwrap_or(0) == 0 || bc.telegram_message_id.unwrap_or(0) <= 0)
        {
            self.repo
                .update_broadcast_progress(broadcast_id, bc.last_user_id, 0, 0, Some("failed"))
                .await?;
            return Ok(());
        }

        let tg = TelegramApi::new(
            self.transport.clone(),
            self.repo.cache.clone(),
            self.config.master_token.clone(),
            self.config.master_username.clone(),
        );

        let batch_size = self.config.send_batch.max(1);
        let mut last_id = bc.last_user_id;
        let mut consecutive_429: u32 = 0;

        loop {
            if self.stopping.load(Ordering::SeqCst) {
                break;
            }
            let Some(current) = self.repo.find_master_broadcast(broadcast_id).await? else {
                break;
            };
            if !matches!(current.status.as_str(), "pending" | "running") {
                break;
            }

            let targets = self
                .repo
                .fetch_broadcast_target_batch(&current.target_filter, last_id, batch_size)
                .await?;
            if targets.is_empty() {
                self.complete_master_broadcast(broadcast_id, last_id, &tg)
                    .await?;
                break;
            }

            let mut ok_delta = 0i64;
            let mut fail_delta = 0i64;
            let mut processed = 0i64;
            let mut rate_limited_secs = 0u64;

            for (uid, tg_id) in &targets {
                if self.stopping.load(Ordering::SeqCst) {
                    break;
                }
                if current.from_chat_id == Some(*tg_id) && current.mode != "web_text" {
                    ok_delta += 1;
                    processed += 1;
                    last_id = *uid;
                    continue;
                }

                let res = match current.mode.as_str() {
                    "copy" => {
                        tg.copy_message(
                            *tg_id,
                            current.from_chat_id.unwrap_or(0),
                            current.telegram_message_id.unwrap_or(0),
                        )
                        .await
                    }
                    "forward" => {
                        tg.forward_message(
                            *tg_id,
                            current.from_chat_id.unwrap_or(0),
                            current.telegram_message_id.unwrap_or(0),
                        )
                        .await
                    }
                    _ => {
                        // Send plain text without HTML parse_mode so `<` / `&` never break delivery
                        tg.send_message_plain(
                            current.message_text.as_deref().unwrap_or(""),
                            None,
                            Some(*tg_id),
                        )
                        .await
                    }
                };

                if res.retry_after > 0 {
                    rate_limited_secs = res.retry_after;
                    break;
                }

                if res.ok {
                    ok_delta += 1;
                } else {
                    fail_delta += 1;
                }
                last_id = *uid;
                processed += 1;

                if processed % 20 == 0 {
                    self.repo
                        .update_broadcast_progress(
                            broadcast_id,
                            last_id,
                            ok_delta,
                            fail_delta,
                            None,
                        )
                        .await?;
                    ok_delta = 0;
                    fail_delta = 0;
                }
            }

            self.repo
                .update_broadcast_progress(broadcast_id, last_id, ok_delta, fail_delta, None)
                .await?;
            let _ = self
                .repo
                .set_heartbeat_setting("last_cron_sender", &Utc::now().timestamp().to_string())
                .await;

            if self.stopping.load(Ordering::SeqCst) {
                break;
            }

            if processed > 0 {
                consecutive_429 = 0;
            }

            if rate_limited_secs > 0 {
                consecutive_429 = consecutive_429.saturating_add(1);
                warn!(
                    broadcast_id,
                    retry_after = rate_limited_secs,
                    consecutive_429,
                    "Telegram 429 rate limit hit; backing off"
                );
                if self.transport.is_sandbox() || consecutive_429 >= MAX_CONSECUTIVE_MASTER_429 {
                    warn!(
                        broadcast_id,
                        consecutive_429,
                        "Master broadcast 429 retry cap reached; pausing until next poll cycle"
                    );
                    break;
                }
                tokio::time::sleep(Duration::from_secs(rate_limited_secs.min(60) + 1)).await;
                continue;
            }

            if (targets.len() as i64) < batch_size {
                self.complete_master_broadcast(broadcast_id, last_id, &tg)
                    .await?;
                break;
            }
        }

        Ok(())
    }

    async fn complete_master_broadcast(
        &self,
        broadcast_id: i64,
        last_id: i64,
        tg: &TelegramApi,
    ) -> haji_domain::error::DomainResult<()> {
        self.repo
            .update_broadcast_progress(broadcast_id, last_id, 0, 0, Some("completed"))
            .await?;

        let Some(final_bc) = self.repo.find_master_broadcast(broadcast_id).await? else {
            return Ok(());
        };
        if final_bc.status == "cancelled" {
            return Ok(());
        }
        let _ = self
            .repo
            .set_heartbeat_setting("blocked", &final_bc.fail_count.to_string())
            .await;

        let mode_label = match final_bc.mode.as_str() {
            "copy" => "ارسال",
            "forward" => "فوروارد",
            _ => "ارسال وب",
        };
        let msg = format!(
            "✅ عملیات همگانی ({mode_label}) به پایان رسید.\n\n\
             📥 کل مخاطبان: {}\n✅ موفق: {}\n❌ ناموفق: {}\n\n\
             ⁉️ ارسال نشدن به بعضی کاربران به دلیل بلاک کردن ربات از سمت آن‌ها است.",
            final_bc.total_targets, final_bc.ok_count, final_bc.fail_count
        );

        if let Ok(admins) = self
            .repo
            .admin_telegram_ids(self.config.owner_id, &self.config.admin_ids)
            .await
        {
            for aid in admins {
                tg.send_message(&msg, None, None, Some(aid)).await;
            }
        }
        Ok(())
    }

    pub async fn process_child_broadcast(
        &self,
        broadcast_id: i64,
    ) -> haji_domain::error::DomainResult<()> {
        if !self.active_child.insert(broadcast_id) {
            return Ok(());
        }
        let res = self.process_child_broadcast_inner(broadcast_id).await;
        self.active_child.remove(&broadcast_id);
        res
    }

    async fn process_child_broadcast_inner(
        &self,
        broadcast_id: i64,
    ) -> haji_domain::error::DomainResult<()> {
        let Some(cbc) = self.repo.find_child_broadcast(broadcast_id).await? else {
            return Ok(());
        };
        if !matches!(cbc.status.as_str(), "pending" | "queued" | "running") {
            return Ok(());
        }
        // Claim BEFORE handling deleted-bot, sandbox, or missing-token paths so concurrent replicas
        // can never double-increment `ok_count` on sandbox broadcasts or race on status updates.
        if !self.repo.claim_child_broadcast(cbc.id).await? {
            return Ok(());
        }

        let Some(bot) = self.repo.find_bot_by_id(cbc.bot_id).await? else {
            // Bot was deleted — mark orphaned broadcast failed instead of looping forever
            self.repo
                .mark_child_broadcast_failed(cbc.id, cbc.last_member_id)
                .await?;
            return Ok(());
        };

        if bot.is_sandbox {
            self.repo
                .update_child_broadcast_progress(cbc.id, 0, cbc.total_targets, 0, Some("sandbox"))
                .await?;
            return Ok(());
        }

        let Some(token) = bot
            .bot_token
            .as_deref()
            .map(str::trim)
            .filter(|s| !s.is_empty())
        else {
            warn!(
                broadcast_id = cbc.id,
                bot_id = bot.id,
                "Live child bot has missing or undecryptable bot_token; marking broadcast failed"
            );
            self.repo
                .mark_child_broadcast_failed(cbc.id, cbc.last_member_id)
                .await?;
            return Ok(());
        };

        let tg = TelegramApi::new(
            self.transport.clone(),
            self.repo.cache.clone(),
            token.to_string(),
            bot.username.clone(),
        );
        let reply_markup = match (
            cbc.button_text.as_deref().filter(|s| !s.is_empty()),
            cbc.button_url.as_deref().filter(|u| is_safe_url(u)),
        ) {
            (Some(bt), Some(bu)) => Some(Keyboards::inline(vec![vec![
                json!({"text": bt, "url": bu.trim()}),
            ]])),
            _ => None,
        };

        let batch_size = self.config.send_batch.max(1);
        let mut last_member_id = cbc.last_member_id;

        loop {
            if self.stopping.load(Ordering::SeqCst) {
                break;
            }
            let Some(current) = self.repo.find_child_broadcast(broadcast_id).await? else {
                break;
            };
            if !matches!(current.status.as_str(), "pending" | "queued" | "running") {
                break;
            }

            let targets = self
                .repo
                .fetch_child_broadcast_target_batch(
                    bot.id,
                    &current.audience,
                    last_member_id,
                    batch_size,
                )
                .await?;
            if targets.is_empty() {
                self.repo
                    .update_child_broadcast_progress(
                        cbc.id,
                        last_member_id,
                        0,
                        0,
                        Some("completed"),
                    )
                    .await?;
                break;
            }

            let mut ok_delta = 0i64;
            let mut fail_delta = 0i64;
            let mut processed = 0i64;

            for (mid, tg_id) in &targets {
                if self.stopping.load(Ordering::SeqCst) {
                    break;
                }
                let mut sent_ok = false;
                for attempt in 0..MAX_429_RETRIES_PER_MSG {
                    let res = tg
                        .send_message_plain(
                            &current.message_text,
                            reply_markup.as_deref(),
                            Some(*tg_id),
                        )
                        .await;
                    if res.retry_after > 0
                        && !self.transport.is_sandbox()
                        && attempt + 1 < MAX_429_RETRIES_PER_MSG
                    {
                        tokio::time::sleep(Duration::from_secs(res.retry_after.min(30) + 1)).await;
                        continue;
                    }
                    sent_ok = res.ok;
                    break;
                }
                if sent_ok {
                    ok_delta += 1;
                } else {
                    fail_delta += 1;
                }
                last_member_id = *mid;
                processed += 1;

                if processed % 20 == 0 {
                    self.repo
                        .update_child_broadcast_progress(
                            cbc.id,
                            last_member_id,
                            ok_delta,
                            fail_delta,
                            None,
                        )
                        .await?;
                    ok_delta = 0;
                    fail_delta = 0;
                }
            }

            let is_done =
                !self.stopping.load(Ordering::SeqCst) && (targets.len() as i64) < batch_size;
            self.repo
                .update_child_broadcast_progress(
                    cbc.id,
                    last_member_id,
                    ok_delta,
                    fail_delta,
                    if is_done { Some("completed") } else { None },
                )
                .await?;

            if is_done || self.stopping.load(Ordering::SeqCst) {
                break;
            }
        }

        Ok(())
    }
}
