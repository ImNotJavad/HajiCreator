use std::collections::HashMap;

use chrono::{DateTime, Duration, NaiveDate, Utc};
use haji_domain::crypto::sha256_hex;
use haji_domain::error::{DomainError, DomainResult};
use haji_domain::jalali::{today_gregorian_tehran, today_tehran};
use haji_domain::models::{
    AdBanner, BotFlow, LockChannel, MediaBundle, MediaItem, SummaryCounts, User,
};
use rand::Rng;

use super::bots::map_lock;
use super::pool::{log_db_warn, DbArg, DbRow};
use super::Repository;

/// Default setting values matching Laravel `SettingService::defaults()`.
pub fn default_master_setting(key: &str) -> &'static str {
    match key {
        "status" => "on",
        "top_active" => "on",
        "contact_active" => "on",
        "inline_search" => "on",
        "site_public_catalog" => "on",
        "caption_mode" => "off",
        "del_mode" => "off",
        "del_time" => "30",
        "top_limit" => "20",
        "seen_time" => "60",
        "antispam_time" => "1",
        "antispam_ban" => "0",
        "ad_pos" => "back",
        _ => "off",
    }
}

fn map_user(row: &DbRow) -> User {
    User {
        id: row.get_i64("id"),
        telegram_id: row.get_opt_i64("telegram_id"),
        name: row.get_str("name"),
        telegram_username: row.get_opt_str("telegram_username"),
        role: row.get_str("role"),
        permissions: row.get_opt_json("permissions"),
        step: row.get_opt_str("step"),
        step_payload: row.get_opt_str("step_payload"),
        is_banned: row.get_bool("is_banned"),
        ban_until: row.get_opt_datetime("ban_until"),
        flood_until: row.get_opt_datetime("flood_until"),
        violations: row.get_i64("violations"),
        coins: row.get_i64("coins"),
        joined_jalali: row.get_opt_str("joined_jalali"),
    }
}

fn map_bundle(row: &DbRow) -> MediaBundle {
    MediaBundle {
        id: row.get_i64("id"),
        code: row.get_str("code"),
        title: row.get_opt_str("title"),
        caption: row.get_opt_str("caption"),
        password: row.get_opt_str("password"),
        max_downloads: row.get_i64("max_downloads"),
        downloads_count: row.get_i64("downloads_count"),
        likes_count: row.get_i64("likes_count"),
        dislikes_count: row.get_i64("dislikes_count"),
        is_public: row.get_bool("is_public"),
        is_active: row.get_bool("is_active"),
        bot_id: row.get_opt_i64("bot_id"),
    }
}

fn map_item(row: &DbRow) -> MediaItem {
    MediaItem {
        id: row.get_i64("id"),
        bundle_id: row.get_i64("bundle_id"),
        source: row.get_str("source"),
        item_type: row.get_str("type"),
        telegram_file_id: row.get_opt_str("telegram_file_id"),
        telegram_thumb_id: row.get_opt_str("telegram_thumb_id"),
        storage_disk: row.get_opt_str("storage_disk"),
        storage_path: row.get_opt_str("storage_path"),
        original_name: row.get_opt_str("original_name"),
        mime_type: row.get_opt_str("mime_type"),
        file_size_bytes: row.get_i64("file_size_bytes"),
        sort_order: row.get_i64("sort_order"),
    }
}

impl Repository {
    pub async fn all_settings_cached(&self) -> DomainResult<HashMap<String, String>> {
        if let Some(cached) = self.cache.get_master_settings() {
            return Ok(cached);
        }
        let kcol = self.db.key_col();
        let q = format!("SELECT {kcol}, value FROM bot_settings");
        let rows = self.db.fetch_all(&q, vec![]).await?;
        let mut map = HashMap::with_capacity(rows.len());
        for r in rows {
            if let Some(v) = r.get_opt_str("value") {
                map.insert(r.get_str("key"), v);
            }
        }
        self.cache.set_master_settings(map.clone());
        Ok(map)
    }

    pub async fn setting_raw(&self, key: &str, default: &str) -> DomainResult<String> {
        let map = self.all_settings_cached().await?;
        Ok(map.get(key).cloned().unwrap_or_else(|| default.to_string()))
    }

    pub async fn setting_is(&self, key: &str) -> DomainResult<bool> {
        let raw = self.setting_raw(key, default_master_setting(key)).await?;
        Ok(matches!(
            raw.to_lowercase().as_str(),
            "on" | "yes" | "1" | "true"
        ))
    }

    pub async fn setting_int(&self, key: &str, default: i64) -> DomainResult<i64> {
        let raw = self.setting_raw(key, default_master_setting(key)).await?;
        Ok(raw.trim().parse().unwrap_or(default))
    }

    pub async fn set_setting(&self, key: &str, value: &str) -> DomainResult<()> {
        self.set_setting_with_invalidation(key, value, true).await
    }

    /// Persist a cron/heartbeat setting without thrashing the 120s Master settings cache.
    pub async fn set_heartbeat_setting(&self, key: &str, value: &str) -> DomainResult<()> {
        self.set_setting_with_invalidation(key, value, false).await
    }

    async fn set_setting_with_invalidation(
        &self,
        key: &str,
        value: &str,
        invalidate: bool,
    ) -> DomainResult<()> {
        let now = Utc::now();
        let kcol = self.db.key_col();
        let upd_q = format!("UPDATE bot_settings SET value = ?, updated_at = ? WHERE {kcol} = ?");
        let affected = self
            .db
            .execute(&upd_q, vec![value.into(), now.into(), key.into()])
            .await?;
        if affected == 0 {
            if self.db.is_mysql() {
                let ins_q = format!(
                    "INSERT INTO bot_settings ({kcol}, value, updated_at) VALUES (?, ?, ?) \
                     ON DUPLICATE KEY UPDATE value = ?, updated_at = ?"
                );
                self.db
                    .execute(
                        &ins_q,
                        vec![
                            key.into(),
                            value.into(),
                            now.into(),
                            value.into(),
                            now.into(),
                        ],
                    )
                    .await?;
            } else {
                let ins_q = format!(
                    "INSERT INTO bot_settings ({kcol}, value, updated_at) VALUES (?, ?, ?) \
                     ON CONFLICT ({kcol}) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at"
                );
                self.db
                    .execute(&ins_q, vec![key.into(), value.into(), now.into()])
                    .await?;
            }
        }
        if invalidate {
            self.cache.invalidate_master();
        }
        Ok(())
    }

    pub async fn active_flows_cached(&self) -> DomainResult<Vec<BotFlow>> {
        if let Some(cached) = self.cache.get_master_flows() {
            return Ok(cached);
        }
        let rows = self
            .db
            .fetch_all(
                "SELECT * FROM bot_flows WHERE is_active = ? ORDER BY sort_order ASC, id ASC",
                vec![true.into()],
            )
            .await?;
        let flows: Vec<BotFlow> = rows
            .iter()
            .map(|r| BotFlow {
                id: r.get_i64("id"),
                name: r.get_str("name"),
                trigger_type: r.get_str("trigger_type"),
                trigger_value: r.get_str("trigger_value"),
                response_text: r.get_str("response_text"),
                inline_buttons: r.get_opt_json("inline_buttons"),
                show_in_main_menu: r.get_bool("show_in_main_menu"),
                show_in_bot_commands: r.get_bool("show_in_bot_commands"),
                sort_order: r.get_i64("sort_order"),
                is_active: r.get_bool("is_active"),
            })
            .collect();
        self.cache.set_master_flows(flows.clone());
        Ok(flows)
    }

    pub async fn find_user_by_tg_id(&self, tg_id: i64) -> DomainResult<Option<User>> {
        let row = self
            .db
            .fetch_optional(
                "SELECT * FROM users WHERE telegram_id = ? LIMIT 1",
                vec![tg_id.into()],
            )
            .await?;
        Ok(row.as_ref().map(map_user))
    }

    /// Find or create a Master Bot Telegram user.
    /// SECURITY: `owner_id` grants `"owner"`, while `admin_ids` grants ONLY `"admin"` (NEVER `"owner"`).
    pub async fn find_or_create_telegram_user(
        &self,
        tg_id: i64,
        first_name: &str,
        username: Option<&str>,
        owner_id: i64,
        admin_ids: &[i64],
    ) -> DomainResult<User> {
        let is_config_owner = owner_id > 0 && tg_id == owner_id;
        let is_config_admin = !is_config_owner && admin_ids.contains(&tg_id);
        let now = Utc::now();

        if let Some(mut user) = self.find_user_by_tg_id(tg_id).await? {
            let mut dirty = false;
            if !first_name.is_empty() && user.name != first_name {
                user.name = first_name.to_string();
                dirty = true;
            }
            let new_un = username.map(ToString::to_string);
            if user.telegram_username != new_un {
                user.telegram_username = new_un;
                dirty = true;
            }
            if is_config_owner && user.role != "owner" {
                user.role = "owner".to_string();
                dirty = true;
            } else if is_config_admin && user.role == "user" {
                user.role = "admin".to_string();
                dirty = true;
            }
            if dirty {
                self.db
                    .execute(
                        "UPDATE users SET name = ?, telegram_username = ?, role = ?, updated_at = ? WHERE id = ?",
                        vec![
                            user.name.clone().into(),
                            user.telegram_username.clone().into(),
                            user.role.clone().into(),
                            now.into(),
                            user.id.into(),
                        ],
                    )
                    .await?;
            }
            return Ok(user);
        }

        let display_name = if first_name.is_empty() {
            format!("کاربر {tg_id}")
        } else {
            first_name.to_string()
        };
        let role = if is_config_owner {
            "owner"
        } else if is_config_admin {
            "admin"
        } else {
            "user"
        };
        let jalali_today = today_tehran(now);

        let ins_sql = if self.db.is_mysql() {
            "INSERT IGNORE INTO users (telegram_id, name, telegram_username, role, is_banned, violations, coins, bot_slots, joined_jalali, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, 0, 50, 2, ?, ?, ?)"
        } else {
            "INSERT INTO users (telegram_id, name, telegram_username, role, is_banned, violations, coins, bot_slots, joined_jalali, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, 0, 50, 2, ?, ?, ?) ON CONFLICT DO NOTHING"
        };

        self.db
            .execute(
                ins_sql,
                vec![
                    tg_id.into(),
                    display_name.into(),
                    username.map(ToString::to_string).into(),
                    role.into(),
                    false.into(),
                    jalali_today.into(),
                    now.into(),
                    now.into(),
                ],
            )
            .await?;

        self.find_user_by_tg_id(tg_id)
            .await?
            .ok_or_else(|| DomainError::Database("failed to read created user".into()))
    }

    /// Targeted step update for Master Bot users (never clobbers `is_banned`/`ban_until`/`violations`).
    pub async fn update_user_step(
        &self,
        user_id: i64,
        step: Option<&str>,
        step_payload: Option<&str>,
    ) -> DomainResult<()> {
        let now = Utc::now();
        self.db
            .execute(
                "UPDATE users SET step = ?, step_payload = ?, updated_at = ? WHERE id = ?",
                vec![
                    step.map(ToString::to_string).into(),
                    step_payload.map(ToString::to_string).into(),
                    now.into(),
                    user_id.into(),
                ],
            )
            .await?;
        Ok(())
    }

    pub async fn update_user_state(&self, u: &User) -> DomainResult<()> {
        let now = Utc::now();
        self.db
            .execute(
                "UPDATE users SET step = ?, step_payload = ?, ban_until = ?, flood_until = ?, violations = ?, updated_at = ? WHERE id = ?",
                vec![
                    u.step.clone().into(),
                    u.step_payload.clone().into(),
                    u.ban_until.into(),
                    u.flood_until.into(),
                    u.violations.into(),
                    now.into(),
                    u.id.into(),
                ],
            )
            .await?;
        Ok(())
    }

    /// Issue an 8-char uppercase hex OTP atomically in `web_login_tokens` (compatible with Laravel `/auth/otp`).
    pub async fn issue_web_login_otp(&self, user: &User) -> DomainResult<String> {
        let Some(tg_id) = user.telegram_id.filter(|&id| id > 0) else {
            return Err(DomainError::Validation(
                "user has no telegram_id linked".into(),
            ));
        };
        let bytes: [u8; 4] = rand::thread_rng().gen();
        let code = hex::encode_upper(bytes);
        let hash = sha256_hex(&code);
        let now = Utc::now();
        let expires = now + Duration::minutes(10);

        let tx = self.db.begin_scoped().await?;
        if let Err(e) = tx
            .execute(
                "DELETE FROM web_login_tokens WHERE telegram_id = ? AND used_at IS NULL",
                vec![tg_id.into()],
            )
            .await
        {
            let _ = tx.rollback_scoped().await;
            return Err(e);
        }
        if let Err(e) = tx
            .insert_returning_id(
                "INSERT INTO web_login_tokens (user_id, telegram_id, token_hash, expires_at, created_at) VALUES (?, ?, ?, ?, ?)",
                vec![user.id.into(), tg_id.into(), hash.into(), expires.into(), now.into()],
            )
            .await
        {
            let _ = tx.rollback_scoped().await;
            return Err(e);
        }
        tx.commit_scoped().await?;
        Ok(code)
    }

    /// Look up active bundle by code with STRICT multi-tenant bot isolation:
    /// - Child bots (`Some(bid)`) can ONLY access bundles belonging to `bot_id = bid`.
    /// - Master bot (`None`) accesses Master bundles (`bot_id IS NULL`).
    pub async fn find_active_bundle_by_code(
        &self,
        code: &str,
        bot_id: Option<i64>,
    ) -> DomainResult<Option<(MediaBundle, Vec<MediaItem>)>> {
        let row = match bot_id {
            Some(bid) => {
                self.db
                    .fetch_optional(
                        "SELECT * FROM media_bundles WHERE code = ? AND is_active = ? AND bot_id = ? LIMIT 1",
                        vec![code.into(), true.into(), bid.into()],
                    )
                    .await?
            }
            None => {
                self.db
                    .fetch_optional(
                        "SELECT * FROM media_bundles WHERE code = ? AND is_active = ? AND bot_id IS NULL LIMIT 1",
                        vec![code.into(), true.into()],
                    )
                    .await?
            }
        };
        let Some(r) = row else { return Ok(None) };
        let bundle = map_bundle(&r);
        let items = self.bundle_items(bundle.id).await?;
        Ok(Some((bundle, items)))
    }

    pub async fn find_bundle_by_id(&self, id: i64) -> DomainResult<Option<MediaBundle>> {
        let row = self
            .db
            .fetch_optional(
                "SELECT * FROM media_bundles WHERE id = ? LIMIT 1",
                vec![id.into()],
            )
            .await?;
        Ok(row.as_ref().map(map_bundle))
    }

    pub async fn bundle_items(&self, bundle_id: i64) -> DomainResult<Vec<MediaItem>> {
        let rows = self
            .db
            .fetch_all(
                "SELECT * FROM media_items WHERE bundle_id = ? ORDER BY sort_order ASC, id ASC",
                vec![bundle_id.into()],
            )
            .await?;
        Ok(rows.iter().map(map_item).collect())
    }

    pub async fn batch_bundle_items(
        &self,
        bundle_ids: &[i64],
    ) -> DomainResult<HashMap<i64, Vec<MediaItem>>> {
        let mut grouped: HashMap<i64, Vec<MediaItem>> = HashMap::new();
        if bundle_ids.is_empty() {
            return Ok(grouped);
        }
        let placeholders = vec!["?"; bundle_ids.len()].join(", ");
        let sql = format!(
            "SELECT * FROM media_items WHERE bundle_id IN ({placeholders}) ORDER BY sort_order ASC, id ASC"
        );
        let args: Vec<DbArg> = bundle_ids.iter().copied().map(DbArg::from).collect();
        let rows = self.db.fetch_all(&sql, args).await?;
        for r in &rows {
            let item = map_item(r);
            grouped.entry(item.bundle_id).or_default().push(item);
        }
        Ok(grouped)
    }

    pub async fn update_bundle_password_hash(
        &self,
        bundle_id: i64,
        hash: &str,
    ) -> DomainResult<()> {
        let now = Utc::now();
        self.db
            .execute(
                "UPDATE media_bundles SET password = ?, updated_at = ? WHERE id = ?",
                vec![hash.into(), now.into(), bundle_id.into()],
            )
            .await?;
        Ok(())
    }

    pub async fn update_item_file_id(&self, item_id: i64, file_id: &str) -> DomainResult<()> {
        let now = Utc::now();
        self.db
            .execute(
                "UPDATE media_items SET telegram_file_id = ?, updated_at = ? WHERE id = ?",
                vec![file_id.into(), now.into(), item_id.into()],
            )
            .await?;
        Ok(())
    }

    pub async fn record_download_atomic(
        &self,
        bundle_id: i64,
        user_id: Option<i64>,
        source: &str,
    ) -> DomainResult<bool> {
        let updated = self
            .db
            .execute(
                "UPDATE media_bundles SET downloads_count = downloads_count + 1 \
                 WHERE id = ? AND (max_downloads = 0 OR downloads_count < max_downloads)",
                vec![bundle_id.into()],
            )
            .await?;
        if updated == 0 {
            return Ok(false);
        }
        if let Some(uid) = user_id {
            let now = Utc::now();
            let dl_sql = if self.db.is_mysql() {
                "INSERT IGNORE INTO media_downloads (bundle_id, user_id, source, created_at) VALUES (?, ?, ?, ?)"
            } else {
                "INSERT INTO media_downloads (bundle_id, user_id, source, created_at) VALUES (?, ?, ?, ?) ON CONFLICT DO NOTHING"
            };
            if let Err(e) = self
                .db
                .execute(
                    dl_sql,
                    vec![bundle_id.into(), uid.into(), source.into(), now.into()],
                )
                .await
            {
                log_db_warn("record_download_atomic.insert_download", &e);
            }
        }
        Ok(true)
    }

    /// Release a reserved download slot if Telegram delivery completely failed.
    pub async fn release_download_slot(&self, bundle_id: i64) -> DomainResult<()> {
        self.db
            .execute(
                "UPDATE media_bundles SET downloads_count = CASE WHEN downloads_count > 0 THEN downloads_count - 1 ELSE 0 END WHERE id = ?",
                vec![bundle_id.into()],
            )
            .await?;
        Ok(())
    }

    /// Atomic duplicate-guarded like/dislike reaction inside a transaction (PG `25P02`-safe). Returns `None` if duplicate.
    pub async fn react_to_bundle(
        &self,
        bundle_id: i64,
        user_id: i64,
        is_like: bool,
    ) -> DomainResult<Option<(i64, i64)>> {
        let tx = self.db.begin_scoped().await?;
        let now = Utc::now();
        let ins_sql = if tx.is_mysql() {
            "INSERT IGNORE INTO media_reactions (bundle_id, user_id, is_like, created_at, updated_at) VALUES (?, ?, ?, ?, ?)"
        } else {
            "INSERT INTO media_reactions (bundle_id, user_id, is_like, created_at, updated_at) VALUES (?, ?, ?, ?, ?) ON CONFLICT DO NOTHING"
        };
        let affected = match tx
            .execute(
                ins_sql,
                vec![
                    bundle_id.into(),
                    user_id.into(),
                    is_like.into(),
                    now.into(),
                    now.into(),
                ],
            )
            .await
        {
            Ok(n) => n,
            Err(e) => {
                let _ = tx.rollback_scoped().await;
                return Err(e);
            }
        };

        if affected == 0 {
            let _ = tx.rollback_scoped().await;
            return Ok(None);
        }

        let col = if is_like {
            "likes_count"
        } else {
            "dislikes_count"
        };
        if let Err(e) = tx
            .execute(
                &format!("UPDATE media_bundles SET {col} = {col} + 1 WHERE id = ?"),
                vec![bundle_id.into()],
            )
            .await
        {
            let _ = tx.rollback_scoped().await;
            return Err(e);
        }

        let tx_repo = self.with_db(tx.clone());
        let b = match tx_repo.find_bundle_by_id(bundle_id).await {
            Ok(val) => val,
            Err(e) => {
                let _ = tx.rollback_scoped().await;
                return Err(e);
            }
        };
        tx.commit_scoped().await?;
        Ok(b.map(|x| (x.likes_count, x.dislikes_count)))
    }

    pub async fn active_seen_lock(&self) -> DomainResult<Option<LockChannel>> {
        let row = self
            .db
            .fetch_optional(
                "SELECT * FROM lock_channels WHERE bot_id IS NULL AND kind = 'seen' AND is_active = ? LIMIT 1",
                vec![true.into()],
            )
            .await?;
        Ok(row.as_ref().map(map_lock))
    }

    pub async fn active_ads_at(&self, position: &str) -> DomainResult<Vec<AdBanner>> {
        let rows = self
            .db
            .fetch_all(
                "SELECT * FROM ad_banners WHERE is_active = ? AND position = ? AND kind IN ('text', 'telegram_media')",
                vec![true.into(), position.into()],
            )
            .await?;
        Ok(rows
            .iter()
            .map(|r| AdBanner {
                id: r.get_i64("id"),
                kind: r.get_str("kind"),
                telegram_chat_id: r.get_opt_i64("telegram_chat_id"),
                telegram_message_id: r.get_opt_i64("telegram_message_id"),
                title: r.get_opt_str("title"),
                text: r.get_opt_str("text"),
                target_url: r.get_opt_str("target_url"),
                position: r.get_str("position"),
                is_active: r.get_bool("is_active"),
            })
            .collect())
    }

    pub async fn top_bundles(&self, limit: i64) -> DomainResult<Vec<MediaBundle>> {
        let rows = self
            .db
            .fetch_all(
                "SELECT * FROM media_bundles WHERE is_active = ? AND is_public = ? AND bot_id IS NULL ORDER BY downloads_count DESC, id DESC LIMIT ?",
                vec![true.into(), true.into(), limit.into()],
            )
            .await?;
        Ok(rows.iter().map(map_bundle).collect())
    }

    /// Public Master Bot inline search — strictly filters `is_public = true AND bot_id IS NULL`
    /// and batch-loads `media_items` (zero N+1 queries, PostgreSQL ILIKE-safe).
    pub async fn search_bundles_inline(
        &self,
        term: &str,
    ) -> DomainResult<Vec<(MediaBundle, Vec<MediaItem>)>> {
        let rows = if term.trim().is_empty() {
            self.db
                .fetch_all(
                    "SELECT * FROM media_bundles \
                     WHERE is_active = ? AND is_public = ? AND bot_id IS NULL \
                     ORDER BY downloads_count DESC, id DESC LIMIT 10",
                    vec![true.into(), true.into()],
                )
                .await?
        } else {
            let escaped = term
                .trim()
                .replace('!', "!!")
                .replace('%', "!%")
                .replace('_', "!_");
            let like = format!("%{escaped}%");
            let op = self.db.like_op();
            let sql = format!(
                "SELECT * FROM media_bundles \
                 WHERE is_active = ? AND is_public = ? AND bot_id IS NULL \
                 AND (code {op} ? ESCAPE '!' OR title {op} ? ESCAPE '!' OR caption {op} ? ESCAPE '!') \
                 ORDER BY id DESC LIMIT 20"
            );
            self.db
                .fetch_all(
                    &sql,
                    vec![
                        true.into(),
                        true.into(),
                        like.clone().into(),
                        like.clone().into(),
                        like.into(),
                    ],
                )
                .await?
        };
        let bundles: Vec<MediaBundle> = rows.iter().map(map_bundle).collect();
        let ids: Vec<i64> = bundles.iter().map(|b| b.id).collect();
        let mut items_map = self.batch_bundle_items(&ids).await?;
        let out = bundles
            .into_iter()
            .map(|b| {
                let items = items_map.remove(&b.id).unwrap_or_default();
                (b, items)
            })
            .collect();
        Ok(out)
    }

    pub async fn create_support_ticket(
        &self,
        user_id: i64,
        body: &str,
        subject: &str,
        tg_msg_id: Option<i64>,
    ) -> DomainResult<i64> {
        let now = Utc::now();
        let tx = self.db.begin_scoped().await?;
        let tid = match tx
            .insert_returning_id(
                "INSERT INTO tickets (user_id, subject, status, channel, created_at, updated_at) VALUES (?, ?, 'open', 'telegram', ?, ?)",
                vec![user_id.into(), subject.into(), now.into(), now.into()],
            )
            .await
        {
            Ok(id) => id,
            Err(e) => {
                let _ = tx.rollback_scoped().await;
                return Err(e);
            }
        };
        if let Err(e) = tx
            .insert_returning_id(
                "INSERT INTO ticket_messages (ticket_id, sender_id, sender_role, body, telegram_message_id, created_at, updated_at) \
                 VALUES (?, ?, 'user', ?, ?, ?, ?)",
                vec![tid.into(), user_id.into(), body.into(), tg_msg_id.into(), now.into(), now.into()],
            )
            .await
        {
            let _ = tx.rollback_scoped().await;
            return Err(e);
        }
        tx.commit_scoped().await?;
        Ok(tid)
    }

    /// Close a Master Bot support ticket and return the owner user's telegram_id (for `tktclose|{id}` callback).
    pub async fn close_support_ticket(&self, ticket_id: i64) -> DomainResult<Option<i64>> {
        let row = self
            .db
            .fetch_optional(
                "SELECT t.id, u.telegram_id FROM tickets t LEFT JOIN users u ON u.id = t.user_id WHERE t.id = ? LIMIT 1",
                vec![ticket_id.into()],
            )
            .await?;
        let Some(r) = row else { return Ok(None) };
        let now = Utc::now();
        self.db
            .execute(
                "UPDATE tickets SET status = 'closed', updated_at = ? WHERE id = ?",
                vec![now.into(), ticket_id.into()],
            )
            .await?;
        Ok(Some(r.get_opt_i64("telegram_id").unwrap_or(0)))
    }

    /// Record an admin reply on the latest open/answered ticket for a user (used by `reply|{tgId}` callback flow).
    pub async fn record_admin_ticket_reply_by_tg(
        &self,
        target_tg_id: i64,
        admin_user_id: i64,
        body: &str,
        source_msg_id: Option<i64>,
    ) -> DomainResult<Option<i64>> {
        let row = self
            .db
            .fetch_optional(
                "SELECT t.id FROM tickets t \
                 INNER JOIN users u ON u.id = t.user_id \
                 WHERE u.telegram_id = ? \
                 ORDER BY CASE WHEN t.status <> 'closed' THEN 0 ELSE 1 END ASC, t.id DESC LIMIT 1",
                vec![target_tg_id.into()],
            )
            .await?;
        let Some(r) = row else { return Ok(None) };
        let ticket_id = r.get_i64("id");
        let now = Utc::now();
        let tx = self.db.begin_scoped().await?;
        if let Err(e) = tx
            .insert_returning_id(
                "INSERT INTO ticket_messages (ticket_id, sender_id, sender_role, body, telegram_message_id, created_at, updated_at) \
                 VALUES (?, ?, 'admin', ?, ?, ?, ?)",
                vec![
                    ticket_id.into(),
                    admin_user_id.into(),
                    body.into(),
                    source_msg_id.into(),
                    now.into(),
                    now.into(),
                ],
            )
            .await
        {
            let _ = tx.rollback_scoped().await;
            return Err(e);
        }
        if let Err(e) = tx
            .execute(
                "UPDATE tickets SET status = 'answered', updated_at = ? WHERE id = ?",
                vec![now.into(), ticket_id.into()],
            )
            .await
        {
            let _ = tx.rollback_scoped().await;
            return Err(e);
        }
        tx.commit_scoped().await?;
        Ok(Some(ticket_id))
    }

    pub async fn admin_telegram_ids(
        &self,
        owner_id: i64,
        extra_admins: &[i64],
    ) -> DomainResult<Vec<i64>> {
        let rows = self
            .db
            .fetch_all(
                "SELECT telegram_id FROM users WHERE role IN ('owner', 'admin') AND telegram_id IS NOT NULL",
                vec![],
            )
            .await?;
        let mut ids: Vec<i64> = rows
            .iter()
            .filter_map(|r| r.get_opt_i64("telegram_id"))
            .collect();
        if owner_id > 0 && !ids.contains(&owner_id) {
            ids.push(owner_id);
        }
        for &aid in extra_admins {
            if aid > 0 && !ids.contains(&aid) {
                ids.push(aid);
            }
        }
        Ok(ids)
    }

    pub async fn summary_counts(&self) -> DomainResult<SummaryCounts> {
        let users = self
            .db
            .fetch_optional("SELECT COUNT(*) AS c FROM users", vec![])
            .await?
            .map(|r| r.get_i64("c"))
            .unwrap_or(0);
        let bundles = self
            .db
            .fetch_optional(
                "SELECT COUNT(*) AS c FROM media_bundles WHERE is_active = ? AND bot_id IS NULL",
                vec![true.into()],
            )
            .await?
            .map(|r| r.get_i64("c"))
            .unwrap_or(0);
        let sum_dl = self.db.cast_sum_expr("downloads_count");
        let downloads = self
            .db
            .fetch_optional(
                &format!("SELECT {sum_dl} AS c FROM media_bundles WHERE bot_id IS NULL"),
                vec![],
            )
            .await?
            .map(|r| r.get_i64("c"))
            .unwrap_or(0);
        let open_tickets = self
            .db
            .fetch_optional(
                "SELECT COUNT(*) AS c FROM tickets WHERE status = 'open'",
                vec![],
            )
            .await?
            .map(|r| r.get_i64("c"))
            .unwrap_or(0);
        let active_bots = self
            .db
            .fetch_optional(
                "SELECT COUNT(*) AS c FROM managed_bots WHERE is_active = ?",
                vec![true.into()],
            )
            .await?
            .map(|r| r.get_i64("c"))
            .unwrap_or(0);
        Ok(SummaryCounts {
            users,
            bundles,
            downloads,
            open_tickets,
            active_bots,
        })
    }

    pub async fn snapshot_daily_stats(
        &self,
        now: DateTime<Utc>,
    ) -> DomainResult<(String, i64, i64, i64)> {
        let jalali = today_tehran(now);
        let greg_str = today_gregorian_tehran(now);
        let greg_date =
            NaiveDate::parse_from_str(&greg_str, "%Y-%m-%d").unwrap_or_else(|_| now.date_naive());

        let total_users = self
            .db
            .fetch_optional("SELECT COUNT(*) AS c FROM users", vec![])
            .await?
            .map(|r| r.get_i64("c"))
            .unwrap_or(0);
        let new_users = self
            .db
            .fetch_optional(
                "SELECT COUNT(*) AS c FROM users WHERE joined_jalali = ?",
                vec![jalali.clone().into()],
            )
            .await?
            .map(|r| r.get_i64("c"))
            .unwrap_or(0);
        let sum_dl = self.db.cast_sum_expr("downloads_count");
        let total_downloads = self
            .db
            .fetch_optional(
                &format!("SELECT {sum_dl} AS c FROM media_bundles WHERE bot_id IS NULL"),
                vec![],
            )
            .await?
            .map(|r| r.get_i64("c"))
            .unwrap_or(0);
        let unique_downloads = self
            .db
            .fetch_optional(
                "SELECT COUNT(*) AS c FROM media_downloads md \
                 INNER JOIN media_bundles mb ON mb.id = md.bundle_id \
                 WHERE mb.bot_id IS NULL",
                vec![],
            )
            .await?
            .map(|r| r.get_i64("c"))
            .unwrap_or(0);

        let upd = self
            .db
            .execute(
                "UPDATE daily_stats SET date_gregorian = ?, total_users = ?, new_users = ?, total_downloads = ?, unique_downloads = ?, updated_at = ? WHERE date_jalali = ?",
                vec![
                    DbArg::Date(greg_date),
                    total_users.into(),
                    new_users.into(),
                    total_downloads.into(),
                    unique_downloads.into(),
                    now.into(),
                    jalali.clone().into(),
                ],
            )
            .await?;

        if upd == 0 {
            if self.db.is_mysql() {
                self.db
                    .execute(
                        "INSERT INTO daily_stats (date_jalali, date_gregorian, total_users, new_users, total_downloads, unique_downloads, created_at, updated_at) \
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?) \
                         ON DUPLICATE KEY UPDATE date_gregorian = ?, total_users = ?, new_users = ?, total_downloads = ?, unique_downloads = ?, updated_at = ?",
                        vec![
                            jalali.clone().into(),
                            DbArg::Date(greg_date),
                            total_users.into(),
                            new_users.into(),
                            total_downloads.into(),
                            unique_downloads.into(),
                            now.into(),
                            now.into(),
                            DbArg::Date(greg_date),
                            total_users.into(),
                            new_users.into(),
                            total_downloads.into(),
                            unique_downloads.into(),
                            now.into(),
                        ],
                    )
                    .await?;
            } else {
                self.db
                    .execute(
                        "INSERT INTO daily_stats (date_jalali, date_gregorian, total_users, new_users, total_downloads, unique_downloads, created_at, updated_at) \
                         VALUES (?, ?, ?, ?, ?, ?, ?, ?) \
                         ON CONFLICT (date_jalali) DO UPDATE SET \
                         date_gregorian = excluded.date_gregorian, total_users = excluded.total_users, \
                         new_users = excluded.new_users, total_downloads = excluded.total_downloads, \
                         unique_downloads = excluded.unique_downloads, updated_at = excluded.updated_at",
                        vec![
                            jalali.clone().into(),
                            DbArg::Date(greg_date),
                            total_users.into(),
                            new_users.into(),
                            total_downloads.into(),
                            unique_downloads.into(),
                            now.into(),
                            now.into(),
                        ],
                    )
                    .await?;
            }
        }
        Ok((jalali, total_users, new_users, total_downloads))
    }
}
