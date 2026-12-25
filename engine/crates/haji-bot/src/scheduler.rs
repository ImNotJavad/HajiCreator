use std::collections::{HashMap, HashSet};
use std::sync::Arc;
use std::time::Duration;

use chrono::Utc;
use haji_domain::error::DomainResult;
use haji_domain::text::escape_html;
use haji_infra::db::Repository;
use haji_infra::telegram::{TelegramApi, TelegramTransport};
use serde_json::Value;
use tokio::time::{Instant, MissedTickBehavior};
use tracing::{info, warn};

use crate::config::BotRuntimeConfig;

/// Native Tokio Background Scheduler replacing Laravel Cron commands:
/// - `hajibot:process-deletions`
/// - `hajibot:expire-locks`
/// - `hajibot:daily-stats`
/// - In-memory cache TTL pruning
#[derive(Clone)]
pub struct MaintenanceScheduler {
    pub repo: Repository,
    pub transport: Arc<dyn TelegramTransport>,
    pub config: BotRuntimeConfig,
}

impl MaintenanceScheduler {
    pub fn new(
        repo: Repository,
        transport: Arc<dyn TelegramTransport>,
        config: BotRuntimeConfig,
    ) -> Self {
        Self {
            repo,
            transport,
            config,
        }
    }

    pub async fn run_forever(self, mut shutdown: tokio::sync::watch::Receiver<bool>) {
        info!(
            "Rust MaintenanceScheduler started (deletions=20s, expire_locks=60s, daily_stats=1h)"
        );
        let start = Instant::now();
        let mut del_tick =
            tokio::time::interval_at(start + Duration::from_secs(20), Duration::from_secs(20));
        let mut lock_tick =
            tokio::time::interval_at(start + Duration::from_secs(60), Duration::from_secs(60));
        let mut stats_tick =
            tokio::time::interval_at(start + Duration::from_secs(120), Duration::from_secs(3600));
        let mut prune_tick =
            tokio::time::interval_at(start + Duration::from_secs(300), Duration::from_secs(300));

        del_tick.set_missed_tick_behavior(MissedTickBehavior::Skip);
        lock_tick.set_missed_tick_behavior(MissedTickBehavior::Skip);
        stats_tick.set_missed_tick_behavior(MissedTickBehavior::Skip);
        prune_tick.set_missed_tick_behavior(MissedTickBehavior::Skip);

        loop {
            tokio::select! {
                _ = del_tick.tick() => {
                    if let Err(e) = self.run_deletions(200).await {
                        warn!(error = %e, "scheduled deletions run failed");
                    }
                }
                _ = lock_tick.tick() => {
                    if let Err(e) = self.run_expire_locks().await {
                        warn!(error = %e, "expire locks run failed");
                    }
                }
                _ = stats_tick.tick() => {
                    if let Err(e) = self.run_daily_stats().await {
                        warn!(error = %e, "daily stats run failed");
                    }
                }
                _ = prune_tick.tick() => {
                    self.repo.cache.prune_expired();
                }
                _ = shutdown.changed() => {
                    info!("MaintenanceScheduler shutting down gracefully");
                    break;
                }
            }
        }
    }

    /// Processes due `scheduled_deletions` safely:
    /// - NEVER falls back to Master Bot token for a deleted/tokenless child bot (cleans orphan row).
    /// - Uses per-bot backoff on 429/5xx/network errors so one stalled bot cannot block other bots.
    /// - Caches bot lookup per tick to eliminate N+1 DB queries.
    pub async fn run_deletions(&self, limit: i64) -> DomainResult<(usize, usize)> {
        let now = Utc::now();
        let due = self.repo.fetch_due_deletions(now, limit.max(1)).await?;
        let total = due.len();
        let mut done = 0usize;

        let master_tg = TelegramApi::new(
            self.transport.clone(),
            self.repo.cache.clone(),
            self.config.master_token.clone(),
            self.config.master_username.clone(),
        );

        let mut bot_apis: HashMap<i64, Option<TelegramApi>> = HashMap::new();
        let mut backed_off_bots: HashSet<Option<i64>> = HashSet::new();

        for row in due {
            if backed_off_bots.contains(&row.bot_id) {
                continue;
            }

            let tg = if let Some(bid) = row.bot_id {
                if let std::collections::hash_map::Entry::Vacant(entry) = bot_apis.entry(bid) {
                    match self.repo.find_bot_by_id(bid).await {
                        Ok(Some(bot)) if !bot.is_sandbox => {
                            let api = bot.bot_token.map(|tok| {
                                TelegramApi::new(
                                    self.transport.clone(),
                                    self.repo.cache.clone(),
                                    tok,
                                    bot.username,
                                )
                            });
                            entry.insert(api);
                        }
                        Ok(Some(_)) | Ok(None) => {
                            entry.insert(None);
                        }
                        Err(e) => {
                            // Transient DB error: do NOT delete scheduled_deletions row; retry on next tick!
                            warn!(
                                bot_id = bid,
                                error = %e,
                                "transient DB error looking up child bot for scheduled deletion; preserving row"
                            );
                            backed_off_bots.insert(row.bot_id);
                            continue;
                        }
                    }
                }
                match bot_apis.get(&bid).and_then(|o| o.as_ref()) {
                    Some(api) => api.clone(),
                    None => {
                        // Orphaned deletion for confirmed deleted/sandbox/tokenless child bot — delete row, NEVER use master_tg!
                        let _ = self.repo.delete_scheduled_deletion(row.id).await;
                        continue;
                    }
                }
            } else {
                master_tg.clone()
            };

            let res = if row.action == "edit" {
                tg.edit_message_text(
                    row.message_id,
                    &self.config.expired_text,
                    None,
                    Some(row.chat_id),
                )
                .await
            } else {
                tg.delete_message(row.message_id, Some(row.chat_id)).await
            };

            // Preserve row on network error / 429 / 5xx and skip only this bot for this tick
            if res.http_status == 0 || res.retry_after > 0 || res.http_status >= 500 {
                backed_off_bots.insert(row.bot_id);
                continue;
            }

            if res.ok {
                done += 1;
            } else {
                let desc = res.description.as_deref().unwrap_or("").to_lowercase();
                if desc.contains("not found")
                    || desc.contains("blocked")
                    || desc.contains("can't be deleted")
                {
                    done += 1;
                }
            }

            self.repo.delete_scheduled_deletion(row.id).await?;
        }

        let _ = self
            .repo
            .set_heartbeat_setting("last_cron_cleaner", &Utc::now().timestamp().to_string())
            .await;

        Ok((done, total))
    }

    pub async fn run_expire_locks(&self) -> DomainResult<usize> {
        let expired = self.repo.expire_temp_locks(Utc::now()).await?;
        let count = expired.len();

        // Restrict Master owner notifications strictly to Master Bot temp locks (`bot_id.is_none()`)
        let master_names: Vec<String> = expired
            .iter()
            .filter(|l| l.bot_id.is_none())
            .map(|l| escape_html(&l.channel_identifier))
            .collect();

        if !master_names.is_empty() && self.config.owner_id > 0 {
            let master_tg = TelegramApi::new(
                self.transport.clone(),
                self.repo.cache.clone(),
                self.config.master_token.clone(),
                self.config.master_username.clone(),
            );
            master_tg
                .send_message(
                    &format!(
                        "⏱ قفل‌های موقت عضویت منقضی و حذف شدند:\n{}",
                        master_names.join("\n")
                    ),
                    None,
                    None,
                    Some(self.config.owner_id),
                )
                .await;
        }

        let _ = self
            .repo
            .set_heartbeat_setting("last_cron_cleaner", &Utc::now().timestamp().to_string())
            .await;
        Ok(count)
    }

    pub async fn run_daily_stats(&self) -> DomainResult<(String, i64, i64, i64)> {
        let snap = self.repo.snapshot_daily_stats(Utc::now()).await?;

        if !self.config.master_token.is_empty() && !self.transport.is_sandbox() {
            let master_tg = TelegramApi::new(
                self.transport.clone(),
                self.repo.cache.clone(),
                self.config.master_token.clone(),
                self.config.master_username.clone(),
            );
            if let Some(info) = master_tg.get_webhook_info().await {
                if let Some(err_date) = info.get("last_error_date").and_then(Value::as_i64) {
                    let last_alert = self
                        .repo
                        .setting_int("webhook_alert_at", 0)
                        .await
                        .unwrap_or(0);
                    if err_date > last_alert {
                        let _ = self
                            .repo
                            .set_setting("webhook_alert_at", &err_date.to_string())
                            .await;
                        if self.config.owner_id > 0 {
                            let msg = escape_html(
                                info.get("last_error_message")
                                    .and_then(Value::as_str)
                                    .unwrap_or("نامشخص"),
                            );
                            let pending = info
                                .get("pending_update_count")
                                .and_then(Value::as_i64)
                                .unwrap_or(0);
                            master_tg
                                .send_message(
                                    &format!("⚠️ خطای وب‌هوک ثبت شد:\n💬 <code>{msg}</code>\n⏳ آپدیت‌های معوق: {pending}"),
                                    None,
                                    None,
                                    Some(self.config.owner_id),
                                )
                                .await;
                        }
                    }
                }
            }
        }

        Ok(snap)
    }
}
