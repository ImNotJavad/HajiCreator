use std::collections::HashSet;

use chrono::{DateTime, Duration, Utc};
use haji_domain::error::DomainResult;
use haji_domain::models::{BotBroadcast, Broadcast, LockChannel, ScheduledDeletion};
use tracing::warn;

use super::bots::map_lock;
use super::pool::DbArg;
use super::Repository;

impl Repository {
    pub async fn insert_scheduled_deletion(
        &self,
        bot_id: Option<i64>,
        chat_id: i64,
        message_id: i64,
        action: &str,
        due_at: DateTime<Utc>,
    ) -> DomainResult<()> {
        let now = Utc::now();
        self.db
            .execute(
                "INSERT INTO scheduled_deletions (bot_id, chat_id, message_id, action, due_at, created_at) VALUES (?, ?, ?, ?, ?, ?)",
                vec![
                    DbArg::OptI64(bot_id),
                    chat_id.into(),
                    message_id.into(),
                    action.into(),
                    due_at.into(),
                    now.into(),
                ],
            )
            .await?;
        Ok(())
    }

    pub async fn fetch_due_deletions(
        &self,
        now: DateTime<Utc>,
        limit: i64,
    ) -> DomainResult<Vec<ScheduledDeletion>> {
        let rows = self
            .db
            .fetch_all(
                "SELECT * FROM scheduled_deletions WHERE due_at <= ? ORDER BY id ASC LIMIT ?",
                vec![now.into(), limit.into()],
            )
            .await?;
        let mut out = Vec::with_capacity(rows.len());
        for r in &rows {
            let Some(due_at) = r.get_opt_datetime("due_at") else {
                warn!(
                    id = r.get_i64("id"),
                    "Skipping scheduled_deletion with unparseable due_at"
                );
                continue;
            };
            if due_at <= now {
                out.push(ScheduledDeletion {
                    id: r.get_i64("id"),
                    bot_id: r.get_opt_i64("bot_id"),
                    chat_id: r.get_i64("chat_id"),
                    message_id: r.get_i64("message_id"),
                    action: r.get_str("action"),
                    due_at,
                });
            }
        }
        Ok(out)
    }

    pub async fn delete_scheduled_deletion(&self, id: i64) -> DomainResult<()> {
        self.db
            .execute(
                "DELETE FROM scheduled_deletions WHERE id = ?",
                vec![id.into()],
            )
            .await?;
        Ok(())
    }

    /// Expire temp locks and selectively invalidate only the affected bot/master lock caches.
    pub async fn expire_temp_locks(&self, now: DateTime<Utc>) -> DomainResult<Vec<LockChannel>> {
        let rows = self
            .db
            .fetch_all(
                "SELECT * FROM lock_channels WHERE kind = 'temp' AND is_active = ? AND expires_at IS NOT NULL AND expires_at <= ?",
                vec![true.into(), now.into()],
            )
            .await?;
        let expired: Vec<LockChannel> = rows.iter().map(map_lock).collect();
        if !expired.is_empty() {
            self.db
                .execute(
                    "UPDATE lock_channels SET is_active = ?, updated_at = ? \
                     WHERE kind = 'temp' AND is_active = ? AND expires_at IS NOT NULL AND expires_at <= ?",
                    vec![false.into(), now.into(), true.into(), now.into()],
                )
                .await?;
            let affected_bots: HashSet<Option<i64>> = expired.iter().map(|l| l.bot_id).collect();
            for bid in affected_bots {
                self.cache.invalidate_locks(bid);
            }
        }
        Ok(expired)
    }

    pub async fn fetch_running_master_broadcasts(&self) -> DomainResult<Vec<Broadcast>> {
        let stale_cutoff = Utc::now() - Duration::seconds(120);
        let rows = self
            .db
            .fetch_all(
                "SELECT * FROM broadcasts \
                 WHERE status = 'pending' OR (status = 'running' AND (updated_at IS NULL OR updated_at <= ?)) \
                 ORDER BY id ASC",
                vec![stale_cutoff.into()],
            )
            .await?;
        Ok(rows.iter().map(map_broadcast).collect())
    }

    pub async fn find_master_broadcast(&self, id: i64) -> DomainResult<Option<Broadcast>> {
        let row = self
            .db
            .fetch_optional(
                "SELECT * FROM broadcasts WHERE id = ? LIMIT 1",
                vec![id.into()],
            )
            .await?;
        Ok(row.as_ref().map(map_broadcast))
    }

    /// Atomically claim a pending or stale (>120s without heartbeat) Master broadcast so multiple replicas never double-send.
    pub async fn claim_master_broadcast(&self, id: i64) -> DomainResult<bool> {
        let now = Utc::now();
        let stale_cutoff = now - Duration::seconds(120);
        let affected = self
            .db
            .execute(
                "UPDATE broadcasts SET status = 'running', started_at = COALESCE(started_at, ?), updated_at = ? \
                 WHERE id = ? AND (status = 'pending' OR (status = 'running' AND (updated_at IS NULL OR updated_at <= ?)))",
                vec![now.into(), now.into(), id.into(), stale_cutoff.into()],
            )
            .await?;
        Ok(affected > 0)
    }

    /// Keyset cursor pagination (`id > after_user_id`) — zero OFFSET scans!
    pub async fn fetch_broadcast_target_batch(
        &self,
        filter: &str,
        after_user_id: i64,
        limit: i64,
    ) -> DomainResult<Vec<(i64, i64)>> {
        let rows = match filter {
            "admins" => {
                self.db
                    .fetch_all(
                        "SELECT id, telegram_id FROM users \
                         WHERE id > ? AND telegram_id IS NOT NULL AND is_banned = ? AND role IN ('admin', 'owner') \
                         ORDER BY id ASC LIMIT ?",
                        vec![after_user_id.into(), false.into(), limit.into()],
                    )
                    .await?
            }
            "active_recent" => {
                let cutoff = Utc::now() - Duration::days(30);
                self.db
                    .fetch_all(
                        "SELECT id, telegram_id FROM users \
                         WHERE id > ? AND telegram_id IS NOT NULL AND is_banned = ? AND updated_at >= ? \
                         ORDER BY id ASC LIMIT ?",
                        vec![after_user_id.into(), false.into(), cutoff.into(), limit.into()],
                    )
                    .await?
            }
            _ => {
                self.db
                    .fetch_all(
                        "SELECT id, telegram_id FROM users \
                         WHERE id > ? AND telegram_id IS NOT NULL AND is_banned = ? \
                         ORDER BY id ASC LIMIT ?",
                        vec![after_user_id.into(), false.into(), limit.into()],
                    )
                    .await?
            }
        };
        Ok(rows
            .iter()
            .filter_map(|r| Some((r.get_i64("id"), r.get_opt_i64("telegram_id")?)))
            .collect())
    }

    /// Update broadcast progress while NEVER overwriting a concurrent `'cancelled'` status.
    pub async fn update_broadcast_progress(
        &self,
        id: i64,
        last_user_id: i64,
        ok_delta: i64,
        fail_delta: i64,
        status: Option<&str>,
    ) -> DomainResult<()> {
        let now = Utc::now();
        if let Some(st) = status {
            let finished = if matches!(st, "completed" | "cancelled" | "failed") {
                Some(now)
            } else {
                None
            };
            self.db
                .execute(
                    "UPDATE broadcasts SET last_user_id = ?, ok_count = ok_count + ?, fail_count = fail_count + ?, \
                     status = CASE WHEN status = 'cancelled' THEN 'cancelled' ELSE ? END, \
                     finished_at = COALESCE(finished_at, ?), updated_at = ? WHERE id = ?",
                    vec![
                        last_user_id.into(),
                        ok_delta.into(),
                        fail_delta.into(),
                        st.into(),
                        finished.into(),
                        now.into(),
                        id.into(),
                    ],
                )
                .await?;
        } else {
            self.db
                .execute(
                    "UPDATE broadcasts SET last_user_id = ?, ok_count = ok_count + ?, fail_count = fail_count + ?, \
                     status = CASE WHEN status = 'cancelled' THEN 'cancelled' ELSE 'running' END, \
                     updated_at = ? WHERE id = ?",
                    vec![
                        last_user_id.into(),
                        ok_delta.into(),
                        fail_delta.into(),
                        now.into(),
                        id.into(),
                    ],
                )
                .await?;
        }
        Ok(())
    }

    pub async fn fetch_pending_child_broadcasts(&self) -> DomainResult<Vec<BotBroadcast>> {
        let stale_cutoff = Utc::now() - Duration::seconds(120);
        let rows = self
            .db
            .fetch_all(
                "SELECT * FROM bot_broadcasts \
                 WHERE status IN ('pending', 'queued') OR (status = 'running' AND (updated_at IS NULL OR updated_at <= ?)) \
                 ORDER BY id ASC",
                vec![stale_cutoff.into()],
            )
            .await?;
        Ok(rows.iter().map(map_child_broadcast).collect())
    }

    pub async fn find_child_broadcast(&self, id: i64) -> DomainResult<Option<BotBroadcast>> {
        let row = self
            .db
            .fetch_optional(
                "SELECT * FROM bot_broadcasts WHERE id = ? LIMIT 1",
                vec![id.into()],
            )
            .await?;
        Ok(row.as_ref().map(map_child_broadcast))
    }

    /// Atomically claim a pending/queued or stale (>120s without heartbeat) child broadcast.
    pub async fn claim_child_broadcast(&self, id: i64) -> DomainResult<bool> {
        let now = Utc::now();
        let stale_cutoff = now - Duration::seconds(120);
        let sql = "UPDATE bot_broadcasts SET status = 'running', started_at = COALESCE(started_at, ?), updated_at = ? \
             WHERE id = ? AND (status IN ('pending', 'queued') OR (status = 'running' AND (updated_at IS NULL OR updated_at <= ?)))";
        let args = vec![now.into(), now.into(), id.into(), stale_cutoff.into()];
        let res = if self.db.is_in_transaction() {
            let sp = self.db.begin_scoped().await?;
            match sp.execute(sql, args).await {
                Ok(n) => {
                    sp.commit_scoped().await?;
                    Ok(n)
                }
                Err(e) => {
                    let _ = sp.rollback_scoped().await;
                    Err(e)
                }
            }
        } else {
            self.db.execute(sql, args).await
        };
        match res {
            Ok(n) => Ok(n > 0),
            Err(e) => {
                let msg = e.to_string().to_ascii_lowercase();
                if msg.contains("started_at")
                    || msg.contains("no such column")
                    || msg.contains("no column")
                    || msg.contains("unknown column")
                    || msg.contains("does not exist")
                {
                    let n = self
                        .db
                        .execute(
                            "UPDATE bot_broadcasts SET status = 'running', updated_at = ? \
                             WHERE id = ? AND (status IN ('pending', 'queued') OR (status = 'running' AND (updated_at IS NULL OR updated_at <= ?)))",
                            vec![now.into(), id.into(), stale_cutoff.into()],
                        )
                        .await?;
                    Ok(n > 0)
                } else {
                    Err(e)
                }
            }
        }
    }

    /// Keyset cursor pagination for child bot broadcasts (`id > after_member_id`).
    pub async fn fetch_child_broadcast_target_batch(
        &self,
        bot_id: i64,
        audience: &str,
        after_member_id: i64,
        limit: i64,
    ) -> DomainResult<Vec<(i64, i64)>> {
        let sql = match audience {
            "verified" => {
                "SELECT id, user_telegram_id FROM bot_members WHERE bot_id = ? AND id > ? AND is_banned = ? \
                 AND (phone_verified_at IS NOT NULL OR captcha_verified_at IS NOT NULL) ORDER BY id ASC LIMIT ?"
            }
            "with_coins" => {
                "SELECT id, user_telegram_id FROM bot_members WHERE bot_id = ? AND id > ? AND is_banned = ? \
                 AND coins > 0 ORDER BY id ASC LIMIT ?"
            }
            _ => {
                "SELECT id, user_telegram_id FROM bot_members WHERE bot_id = ? AND id > ? AND is_banned = ? \
                 ORDER BY id ASC LIMIT ?"
            }
        };
        let rows = self
            .db
            .fetch_all(
                sql,
                vec![
                    bot_id.into(),
                    after_member_id.into(),
                    false.into(),
                    limit.into(),
                ],
            )
            .await?;
        Ok(rows
            .iter()
            .map(|r| (r.get_i64("id"), r.get_i64("user_telegram_id")))
            .collect())
    }

    pub async fn update_child_broadcast_progress(
        &self,
        id: i64,
        last_member_id: i64,
        ok_delta: i64,
        fail_delta: i64,
        status: Option<&str>,
    ) -> DomainResult<()> {
        let now = Utc::now();
        let st = status.unwrap_or("running");
        let finished = if matches!(st, "completed" | "cancelled" | "failed") {
            Some(now)
        } else {
            None
        };
        let sql = "UPDATE bot_broadcasts SET last_member_id = ?, ok_count = ok_count + ?, fail_count = fail_count + ?, \
             status = CASE WHEN status = 'cancelled' THEN 'cancelled' ELSE ? END, \
             finished_at = COALESCE(finished_at, ?), updated_at = ? WHERE id = ?";
        let args = vec![
            last_member_id.into(),
            ok_delta.into(),
            fail_delta.into(),
            st.into(),
            finished.into(),
            now.into(),
            id.into(),
        ];
        let res = if self.db.is_in_transaction() {
            let sp = self.db.begin_scoped().await?;
            match sp.execute(sql, args).await {
                Ok(n) => {
                    sp.commit_scoped().await?;
                    Ok(n)
                }
                Err(e) => {
                    let _ = sp.rollback_scoped().await;
                    Err(e)
                }
            }
        } else {
            self.db.execute(sql, args).await
        };
        if let Err(e) = res {
            let msg = e.to_string().to_ascii_lowercase();
            if msg.contains("last_member_id")
                || msg.contains("finished_at")
                || msg.contains("no such column")
                || msg.contains("no column")
                || msg.contains("unknown column")
                || msg.contains("does not exist")
            {
                // Fallback for pre-migration SQLite fixtures without last_member_id / finished_at
                self.db
                    .execute(
                        "UPDATE bot_broadcasts SET ok_count = ok_count + ?, fail_count = fail_count + ?, \
                         status = CASE WHEN status = 'cancelled' THEN 'cancelled' ELSE ? END, \
                         updated_at = ? WHERE id = ?",
                        vec![ok_delta.into(), fail_delta.into(), st.into(), now.into(), id.into()],
                    )
                    .await?;
            } else {
                return Err(e);
            }
        }
        Ok(())
    }

    pub async fn mark_child_broadcast_failed(
        &self,
        id: i64,
        last_member_id: i64,
    ) -> DomainResult<()> {
        self.update_child_broadcast_progress(id, last_member_id, 0, 0, Some("failed"))
            .await
    }
}

fn map_broadcast(r: &super::pool::DbRow) -> Broadcast {
    Broadcast {
        id: r.get_i64("id"),
        created_by: r.get_opt_i64("created_by"),
        mode: r.get_str("mode"),
        message_text: r.get_opt_str("message_text"),
        from_chat_id: r.get_opt_i64("from_chat_id"),
        telegram_message_id: r.get_opt_i64("telegram_message_id"),
        target_filter: r.get_str("target_filter"),
        status: r.get_str("status"),
        last_user_id: r.get_i64("last_user_id"),
        total_targets: r.get_i64("total_targets"),
        ok_count: r.get_i64("ok_count"),
        fail_count: r.get_i64("fail_count"),
    }
}

fn map_child_broadcast(r: &super::pool::DbRow) -> BotBroadcast {
    BotBroadcast {
        id: r.get_i64("id"),
        bot_id: r.get_i64("bot_id"),
        audience: r.get_str("audience"),
        message_text: r.get_str("message_text"),
        button_text: r.get_opt_str("button_text"),
        button_url: r.get_opt_str("button_url"),
        total_targets: r.get_i64("total_targets"),
        last_member_id: r.get_i64("last_member_id"),
        ok_count: r.get_i64("ok_count"),
        fail_count: r.get_i64("fail_count"),
        status: r.get_str("status"),
    }
}
