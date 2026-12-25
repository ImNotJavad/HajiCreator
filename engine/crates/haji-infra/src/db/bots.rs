use chrono::{DateTime, Utc};
use haji_domain::crypto::resolve_laravel_secret_opt;
use haji_domain::error::DomainResult;
use haji_domain::models::{
    BotKvEntry, BotMember, BotMemberStats, BotNode, BotTextRule, LockChannel, ManagedBot,
};
use serde_json::Value;
use tracing::warn;

use super::pool::{DbArg, DbRow};
use super::Repository;

/// Strict RFC-4122 UUID syntax validator (`8-4-4-4-12` hex digits) so Postgres can query `WHERE b.uuid = CAST(? AS uuid)`
/// using the B-tree unique index without ever triggering `22P02` (`invalid input syntax for type uuid`).
pub fn is_valid_uuid(s: &str) -> bool {
    let bytes = s.as_bytes();
    if bytes.len() != 36 {
        return false;
    }
    for (idx, &b) in bytes.iter().enumerate() {
        match idx {
            8 | 13 | 18 | 23 => {
                if b != b'-' {
                    return false;
                }
            }
            _ => {
                if !b.is_ascii_hexdigit() {
                    return false;
                }
            }
        }
    }
    true
}

fn map_bot(row: &DbRow, app_key: Option<&str>, prev_keys: &[String]) -> ManagedBot {
    let raw_token = row.get_opt_str("bot_token");
    let decrypted = raw_token.as_deref().and_then(|raw| {
        let res = resolve_laravel_secret_opt(raw, app_key, prev_keys);
        if res.is_none() && !raw.trim().is_empty() {
            warn!(
                bot_id = row.get_i64("id"),
                "Failed to decrypt managed_bots.bot_token with APP_KEY"
            );
        }
        res
    });

    let uuid = row
        .get_opt_str("uuid_text")
        .unwrap_or_else(|| row.get_str("uuid"));

    ManagedBot {
        id: row.get_i64("id"),
        uuid,
        owner_id: row.get_i64("owner_id"),
        owner_telegram_id: row.get_opt_i64("owner_telegram_id"),
        name: row.get_str("name"),
        username: row.get_str("username"),
        bot_token_raw: raw_token,
        bot_token: decrypted,
        webhook_secret: row.get_str("webhook_secret"),
        template_slug: row.get_str("template_slug"),
        is_active: row.get_bool("is_active"),
        is_sandbox: row.get_bool("is_sandbox"),
        welcome_text: row.get_opt_str("welcome_text"),
        fallback_text: row.get_opt_str("fallback_text"),
        settings: row
            .get_opt_json("settings")
            .unwrap_or(Value::Object(Default::default())),
        members_count: row.get_i64("members_count"),
        last_update_at: row.get_opt_datetime("last_update_at"),
    }
}

fn map_node(row: &DbRow) -> BotNode {
    BotNode {
        id: row.get_i64("id"),
        bot_id: row.get_i64("bot_id"),
        parent_id: row.get_opt_i64("parent_id"),
        title: row.get_str("title"),
        node_type: row.get_str("node_type"),
        display_mode: row.get_str("display_mode"),
        trigger_value: row.get_opt_str("trigger_value"),
        response_text: row.get_opt_str("response_text"),
        bundle_id: row.get_opt_i64("bundle_id"),
        url: row.get_opt_str("url"),
        payload_json: row.get_opt_json("payload_json"),
        required_channel: row.get_opt_str("required_channel"),
        coin_cost: row.get_i64("coin_cost"),
        max_clicks: row.get_opt_i64("max_clicks"),
        clicks_count: row.get_i64("clicks_count"),
        expires_at: row.get_opt_datetime("expires_at"),
        lock_code: row.get_opt_str("lock_code"),
        auto_edit: row.get_bool("auto_edit"),
        row_order: row.get_i64("row_order"),
        col_order: row.get_i64("col_order"),
        is_active: row.get_bool("is_active"),
    }
}

fn map_member(row: &DbRow) -> BotMember {
    BotMember {
        id: row.get_i64("id"),
        bot_id: row.get_i64("bot_id"),
        user_telegram_id: row.get_i64("user_telegram_id"),
        user_id: row.get_opt_i64("user_id"),
        name: row.get_str("name"),
        username: row.get_opt_str("username"),
        phone: row.get_opt_str("phone"),
        phone_verified_at: row.get_opt_datetime("phone_verified_at"),
        captcha_verified_at: row.get_opt_datetime("captcha_verified_at"),
        wallet_address: row.get_opt_str("wallet_address"),
        role: row.get_str("role"),
        step: row.get_opt_str("step"),
        step_payload: row.get_opt_str("step_payload"),
        current_menu_id: row.get_opt_i64("current_menu_id"),
        coins: row.get_i64("coins"),
        score: row.get_i64("score"),
        referrals_count: row.get_i64("referrals_count"),
        referred_by_tg_id: row.get_opt_i64("referred_by_tg_id"),
        is_banned: row.get_bool("is_banned"),
        violations: row.get_i64("violations"),
        warns_count: row.get_i64("warns_count"),
        muted_until: row.get_opt_datetime("muted_until"),
        flood_until: row.get_opt_datetime("flood_until"),
    }
}

pub(crate) fn map_lock(row: &DbRow) -> LockChannel {
    LockChannel {
        id: row.get_i64("id"),
        bot_id: row.get_opt_i64("bot_id"),
        channel_identifier: row.get_str("channel_identifier"),
        title: row.get_opt_str("title"),
        invite_link: row.get_opt_str("invite_link"),
        kind: row.get_str("kind"),
        is_active: row.get_bool("is_active"),
        expires_at: row.get_opt_datetime("expires_at"),
    }
}

impl Repository {
    pub async fn find_bot_by_uuid(&self, uuid: &str) -> DomainResult<Option<ManagedBot>> {
        let sql = if self.db.is_postgres() {
            if !is_valid_uuid(uuid) {
                return Ok(None);
            }
            "SELECT b.*, CAST(b.uuid AS TEXT) AS uuid_text, u.telegram_id AS owner_telegram_id \
             FROM managed_bots b \
             LEFT JOIN users u ON u.id = b.owner_id \
             WHERE b.uuid = CAST(? AS uuid) LIMIT 1"
        } else {
            "SELECT b.*, u.telegram_id AS owner_telegram_id \
             FROM managed_bots b \
             LEFT JOIN users u ON u.id = b.owner_id \
             WHERE b.uuid = ? LIMIT 1"
        };
        let row = self.db.fetch_optional(sql, vec![uuid.into()]).await?;
        Ok(row
            .as_ref()
            .map(|r| map_bot(r, self.app_key.as_deref(), &self.previous_app_keys)))
    }

    pub async fn find_bot_by_id(&self, id: i64) -> DomainResult<Option<ManagedBot>> {
        let sql = if self.db.is_postgres() {
            "SELECT b.*, CAST(b.uuid AS TEXT) AS uuid_text, u.telegram_id AS owner_telegram_id \
             FROM managed_bots b \
             LEFT JOIN users u ON u.id = b.owner_id \
             WHERE b.id = ? LIMIT 1"
        } else {
            "SELECT b.*, u.telegram_id AS owner_telegram_id \
             FROM managed_bots b \
             LEFT JOIN users u ON u.id = b.owner_id \
             WHERE b.id = ? LIMIT 1"
        };
        let row = self.db.fetch_optional(sql, vec![id.into()]).await?;
        Ok(row
            .as_ref()
            .map(|r| map_bot(r, self.app_key.as_deref(), &self.previous_app_keys)))
    }

    pub async fn touch_bot_last_update(&self, bot_id: i64, now: DateTime<Utc>) -> DomainResult<()> {
        self.db
            .execute(
                "UPDATE managed_bots SET last_update_at = ?, updated_at = ? WHERE id = ?",
                vec![now.into(), now.into(), bot_id.into()],
            )
            .await?;
        Ok(())
    }

    pub async fn active_nodes_cached(&self, bot_id: i64) -> DomainResult<Vec<BotNode>> {
        if let Some(cached) = self.cache.get_bot_nodes(bot_id) {
            return Ok(cached);
        }
        let rows = self
            .db
            .fetch_all(
                "SELECT * FROM bot_nodes WHERE bot_id = ? AND is_active = ? ORDER BY row_order ASC, col_order ASC, id ASC",
                vec![bot_id.into(), true.into()],
            )
            .await?;
        let nodes: Vec<BotNode> = rows.iter().map(map_node).collect();
        self.cache.set_bot_nodes(bot_id, nodes.clone());
        Ok(nodes)
    }

    pub async fn count_bot_nodes(&self, bot_id: i64) -> DomainResult<i64> {
        let row = self
            .db
            .fetch_optional(
                "SELECT COUNT(*) AS cnt FROM bot_nodes WHERE bot_id = ?",
                vec![bot_id.into()],
            )
            .await?;
        Ok(row.map(|r| r.get_i64("cnt")).unwrap_or(0))
    }

    pub async fn active_join_locks_cached(
        &self,
        bot_id: Option<i64>,
    ) -> DomainResult<Vec<LockChannel>> {
        let now = Utc::now();
        if let Some(cached) = self.cache.get_locks(bot_id) {
            // Re-filter expired temp locks on cache read so expired locks are never enforced up to 120s
            let live: Vec<LockChannel> = cached
                .into_iter()
                .filter(|l| l.expires_at.map(|e| e > now).unwrap_or(true))
                .collect();
            return Ok(live);
        }
        let rows = match bot_id {
            Some(bid) => {
                self.db
                    .fetch_all(
                        "SELECT * FROM lock_channels \
                         WHERE bot_id = ? AND is_active = ? AND kind IN ('public', 'private', 'temp') \
                         AND (expires_at IS NULL OR expires_at > ?) \
                         ORDER BY id ASC",
                        vec![bid.into(), true.into(), now.into()],
                    )
                    .await?
            }
            None => {
                self.db
                    .fetch_all(
                        "SELECT * FROM lock_channels \
                         WHERE bot_id IS NULL AND is_active = ? AND kind IN ('public', 'private', 'temp') \
                         AND (expires_at IS NULL OR expires_at > ?) \
                         ORDER BY id ASC",
                        vec![true.into(), now.into()],
                    )
                    .await?
            }
        };
        let locks: Vec<LockChannel> = rows.iter().map(map_lock).collect();
        self.cache.set_locks(bot_id, locks.clone());
        Ok(locks)
    }

    pub async fn active_text_rules_cached(
        &self,
        bot_id: i64,
        rule_type: &str,
    ) -> DomainResult<Vec<BotTextRule>> {
        if let Some(cached) = self.cache.get_text_rules(bot_id, rule_type) {
            return Ok(cached);
        }
        let rows = self
            .db
            .fetch_all(
                "SELECT * FROM bot_text_rules WHERE bot_id = ? AND rule_type = ? AND is_active = ? ORDER BY id ASC",
                vec![bot_id.into(), rule_type.into(), true.into()],
            )
            .await?;
        let rules: Vec<BotTextRule> = rows
            .iter()
            .map(|r| BotTextRule {
                id: r.get_i64("id"),
                bot_id: r.get_i64("bot_id"),
                rule_type: r.get_str("rule_type"),
                pattern: r.get_str("pattern"),
                replacement: r.get_opt_str("replacement"),
                is_active: r.get_bool("is_active"),
            })
            .collect();
        self.cache.set_text_rules(bot_id, rule_type, rules.clone());
        Ok(rules)
    }

    pub async fn find_member(&self, bot_id: i64, tg_id: i64) -> DomainResult<Option<BotMember>> {
        let row = self
            .db
            .fetch_optional(
                "SELECT * FROM bot_members WHERE bot_id = ? AND user_telegram_id = ? LIMIT 1",
                vec![bot_id.into(), tg_id.into()],
            )
            .await?;
        Ok(row.as_ref().map(map_member))
    }

    /// Find or create a `bot_members` record safely under concurrency; returns `(member, was_recently_created)`.
    pub async fn find_or_create_member(
        &self,
        bot: &ManagedBot,
        tg_id: i64,
        first_name: &str,
        username: Option<&str>,
    ) -> DomainResult<(BotMember, bool)> {
        if let Some(mut existing) = self.find_member(bot.id, tg_id).await? {
            let new_user = username.map(ToString::to_string);
            let name_changed = !first_name.is_empty() && existing.name != first_name;
            let user_changed = existing.username != new_user;
            if name_changed || user_changed {
                if name_changed {
                    existing.name = first_name.to_string();
                }
                existing.username = new_user;
                let now = Utc::now();
                self.db
                    .execute(
                        "UPDATE bot_members SET name = ?, username = ?, updated_at = ? WHERE id = ?",
                        vec![
                            existing.name.clone().into(),
                            existing.username.clone().into(),
                            now.into(),
                            existing.id.into(),
                        ],
                    )
                    .await?;
            }
            return Ok((existing, false));
        }

        let now = Utc::now();
        let welcome_coins = bot.setting_i64("coin_welcome", 20).max(0);
        let display_name = if first_name.is_empty() {
            format!("کاربر {tg_id}")
        } else {
            first_name.to_string()
        };
        let role = if bot.owner_telegram_id == Some(tg_id) {
            "owner"
        } else {
            "user"
        };

        let insert_sql = if self.db.is_mysql() {
            "INSERT IGNORE INTO bot_members \
             (bot_id, user_telegram_id, name, username, role, coins, score, referrals_count, is_banned, violations, warns_count, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, ?, 0, 0, ?, 0, 0, ?, ?)"
        } else {
            "INSERT INTO bot_members \
             (bot_id, user_telegram_id, name, username, role, coins, score, referrals_count, is_banned, violations, warns_count, created_at, updated_at) \
             VALUES (?, ?, ?, ?, ?, ?, 0, 0, ?, 0, 0, ?, ?) ON CONFLICT DO NOTHING"
        };

        let affected = self
            .db
            .execute(
                insert_sql,
                vec![
                    bot.id.into(),
                    tg_id.into(),
                    display_name.clone().into(),
                    username.map(ToString::to_string).into(),
                    role.into(),
                    welcome_coins.into(),
                    false.into(),
                    now.into(),
                    now.into(),
                ],
            )
            .await?;

        if affected == 0 {
            if let Some(existing) = self.find_member(bot.id, tg_id).await? {
                return Ok((existing, false));
            }
        } else {
            self.db
                .execute(
                    "UPDATE managed_bots SET members_count = members_count + 1 WHERE id = ?",
                    vec![bot.id.into()],
                )
                .await?;
        }

        let member = self.find_member(bot.id, tg_id).await?.unwrap_or(BotMember {
            id: 0,
            bot_id: bot.id,
            user_telegram_id: tg_id,
            user_id: None,
            name: display_name,
            username: username.map(ToString::to_string),
            phone: None,
            phone_verified_at: None,
            captcha_verified_at: None,
            wallet_address: None,
            role: role.to_string(),
            step: None,
            step_payload: None,
            current_menu_id: None,
            coins: welcome_coins,
            score: 0,
            referrals_count: 0,
            referred_by_tg_id: None,
            is_banned: false,
            violations: 0,
            warns_count: 0,
            muted_until: None,
            flood_until: None,
        });
        Ok((member, affected > 0))
    }

    /// Targeted update for conversation step & payload (does NOT clobber coins/score/is_banned/warns).
    pub async fn update_member_step(
        &self,
        member_id: i64,
        step: Option<&str>,
        step_payload: Option<&str>,
    ) -> DomainResult<()> {
        let now = Utc::now();
        self.db
            .execute(
                "UPDATE bot_members SET step = ?, step_payload = ?, updated_at = ? WHERE id = ?",
                vec![
                    step.map(ToString::to_string).into(),
                    step_payload.map(ToString::to_string).into(),
                    now.into(),
                    member_id.into(),
                ],
            )
            .await?;
        Ok(())
    }

    /// Targeted update for current menu + step clearing.
    pub async fn update_member_menu(
        &self,
        member_id: i64,
        menu_id: Option<i64>,
        step: Option<&str>,
        step_payload: Option<&str>,
    ) -> DomainResult<()> {
        let now = Utc::now();
        self.db
            .execute(
                "UPDATE bot_members SET current_menu_id = ?, step = ?, step_payload = ?, updated_at = ? WHERE id = ?",
                vec![
                    menu_id.into(),
                    step.map(ToString::to_string).into(),
                    step_payload.map(ToString::to_string).into(),
                    now.into(),
                    member_id.into(),
                ],
            )
            .await?;
        Ok(())
    }

    /// Targeted update for captcha/phone verification & wallet (never overwrites coins/score/is_banned).
    pub async fn update_member_state(&self, m: &BotMember) -> DomainResult<()> {
        let now = Utc::now();
        self.db
            .execute(
                "UPDATE bot_members SET \
                 step = ?, step_payload = ?, current_menu_id = ?, phone = ?, \
                 phone_verified_at = ?, captcha_verified_at = ?, wallet_address = ?, \
                 updated_at = ? \
                 WHERE id = ?",
                vec![
                    m.step.clone().into(),
                    m.step_payload.clone().into(),
                    m.current_menu_id.into(),
                    m.phone.clone().into(),
                    m.phone_verified_at.into(),
                    m.captcha_verified_at.into(),
                    m.wallet_address.clone().into(),
                    now.into(),
                    m.id.into(),
                ],
            )
            .await?;
        Ok(())
    }

    /// Targeted atomic moderation state update (warns/violations/mute/ban).
    pub async fn update_member_moderation(
        &self,
        member_id: i64,
        warns_delta: i64,
        violations_delta: i64,
        muted_until: Option<DateTime<Utc>>,
        is_banned: Option<bool>,
    ) -> DomainResult<i64> {
        let now = Utc::now();
        match is_banned {
            Some(ban) => {
                self.db
                    .execute(
                        "UPDATE bot_members SET warns_count = warns_count + ?, violations = violations + ?, \
                         muted_until = ?, is_banned = ?, updated_at = ? WHERE id = ?",
                        vec![
                            warns_delta.into(),
                            violations_delta.into(),
                            muted_until.into(),
                            ban.into(),
                            now.into(),
                            member_id.into(),
                        ],
                    )
                    .await?;
            }
            None => {
                self.db
                    .execute(
                        "UPDATE bot_members SET warns_count = warns_count + ?, violations = violations + ?, \
                         muted_until = COALESCE(?, muted_until), updated_at = ? WHERE id = ?",
                        vec![
                            warns_delta.into(),
                            violations_delta.into(),
                            muted_until.into(),
                            now.into(),
                            member_id.into(),
                        ],
                    )
                    .await?;
            }
        }
        let row = self
            .db
            .fetch_optional(
                "SELECT warns_count FROM bot_members WHERE id = ?",
                vec![member_id.into()],
            )
            .await?;
        Ok(row.map(|r| r.get_i64("warns_count")).unwrap_or(0))
    }

    /// Atomic quota claim for `bot_nodes.max_clicks`. Returns `true` if claimed.
    pub async fn claim_node_click(&self, node_id: i64) -> DomainResult<bool> {
        let rows = self
            .db
            .execute(
                "UPDATE bot_nodes SET clicks_count = clicks_count + 1 \
                 WHERE id = ? AND max_clicks IS NOT NULL AND clicks_count < max_clicks",
                vec![node_id.into()],
            )
            .await?;
        Ok(rows > 0)
    }

    /// Transactional coin debit + node click quota claim so 0-coin users cannot burn `max_clicks`.
    /// Uses nested SQL SAVEPOINTs when already inside a transaction (e.g. simulator `dry_run`) so
    /// a quota failure ALWAYS rolls back the coin debit cleanly.
    /// Returns `Ok(Ok(Some(new_balance)))` on success, `Ok(Err("coins"))` if insufficient coins,
    /// `Ok(Err("quota"))` if click quota exhausted.
    pub async fn debit_and_claim_node_click(
        &self,
        member_id: i64,
        coin_cost: i64,
        node_id: i64,
        has_max_clicks: bool,
    ) -> DomainResult<Result<Option<i64>, &'static str>> {
        let tx = self.db.begin_scoped().await?;
        let tx_repo = self.with_db(tx.clone());
        let mut new_balance: Option<i64> = None;

        if coin_cost > 0 {
            match tx_repo
                .atomic_debit_member_coins(member_id, coin_cost)
                .await
            {
                Ok(Some(bal)) => new_balance = Some(bal),
                Ok(None) => {
                    let _ = tx.rollback_scoped().await;
                    return Ok(Err("coins"));
                }
                Err(e) => {
                    let _ = tx.rollback_scoped().await;
                    return Err(e);
                }
            }
        }

        if has_max_clicks {
            match tx_repo.claim_node_click(node_id).await {
                Ok(true) => {}
                Ok(false) => {
                    let _ = tx.rollback_scoped().await;
                    return Ok(Err("quota"));
                }
                Err(e) => {
                    let _ = tx.rollback_scoped().await;
                    return Err(e);
                }
            }
        }

        tx.commit_scoped().await?;
        Ok(Ok(new_balance))
    }

    /// Atomic coin debit on `bot_members`. Returns `Some(new_balance)` if sufficient balance.
    pub async fn atomic_debit_member_coins(
        &self,
        member_id: i64,
        cost: i64,
    ) -> DomainResult<Option<i64>> {
        if cost <= 0 {
            let row = self
                .db
                .fetch_optional(
                    "SELECT coins FROM bot_members WHERE id = ?",
                    vec![member_id.into()],
                )
                .await?;
            return Ok(row.map(|r| r.get_i64("coins")));
        }
        let now = Utc::now();
        let affected = self
            .db
            .execute(
                "UPDATE bot_members SET coins = coins - ?, updated_at = ? WHERE id = ? AND coins >= ?",
                vec![cost.into(), now.into(), member_id.into(), cost.into()],
            )
            .await?;
        if affected == 0 {
            return Ok(None);
        }
        let row = self
            .db
            .fetch_optional(
                "SELECT coins FROM bot_members WHERE id = ?",
                vec![member_id.into()],
            )
            .await?;
        Ok(row.map(|r| r.get_i64("coins")))
    }

    pub async fn add_member_coins(&self, member_id: i64, delta: i64) -> DomainResult<i64> {
        let now = Utc::now();
        self.db
            .execute(
                "UPDATE bot_members SET coins = coins + ?, updated_at = ? WHERE id = ?",
                vec![delta.into(), now.into(), member_id.into()],
            )
            .await?;
        let row = self
            .db
            .fetch_optional(
                "SELECT coins FROM bot_members WHERE id = ?",
                vec![member_id.into()],
            )
            .await?;
        Ok(row.map(|r| r.get_i64("coins")).unwrap_or(0))
    }

    pub async fn add_member_score(&self, member_id: i64, delta: i64) -> DomainResult<i64> {
        let now = Utc::now();
        self.db
            .execute(
                "UPDATE bot_members SET score = score + ?, updated_at = ? WHERE id = ?",
                vec![delta.into(), now.into(), member_id.into()],
            )
            .await?;
        let row = self
            .db
            .fetch_optional(
                "SELECT score FROM bot_members WHERE id = ?",
                vec![member_id.into()],
            )
            .await?;
        Ok(row.map(|r| r.get_i64("score")).unwrap_or(0))
    }

    /// Transactional referral credit: checks `rows_affected == 1` so duplicate/concurrent claims NEVER double-mint coins!
    pub async fn credit_member_referral(
        &self,
        bot_id: i64,
        new_member_id: i64,
        referrer_tg_id: i64,
        reward: i64,
    ) -> DomainResult<bool> {
        let tx = self.db.begin_scoped().await?;
        let tx_repo = self.with_db(tx.clone());

        let referrer = match tx_repo.find_member(bot_id, referrer_tg_id).await {
            Ok(Some(r)) => r,
            Ok(None) => {
                let _ = tx.rollback_scoped().await;
                return Ok(false);
            }
            Err(e) => {
                let _ = tx.rollback_scoped().await;
                return Err(e);
            }
        };
        if referrer.id == new_member_id {
            let _ = tx.rollback_scoped().await;
            return Ok(false);
        }

        let now = Utc::now();
        let affected = match tx
            .execute(
                "UPDATE bot_members SET referred_by_tg_id = ?, updated_at = ? WHERE id = ? AND referred_by_tg_id IS NULL",
                vec![referrer_tg_id.into(), now.into(), new_member_id.into()],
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
            return Ok(false);
        }

        if let Err(e) = tx
            .execute(
                "UPDATE bot_members SET coins = coins + ?, referrals_count = referrals_count + 1, updated_at = ? WHERE id = ?",
                vec![reward.max(0).into(), now.into(), referrer.id.into()],
            )
            .await
        {
            let _ = tx.rollback_scoped().await;
            return Err(e);
        }

        tx.commit_scoped().await?;
        Ok(true)
    }

    /// Transactional withdrawal: debits coins, clears step, and inserts `airdrop_claims` atomically.
    pub async fn debit_and_insert_airdrop_claim(
        &self,
        bot_id: i64,
        member_id: i64,
        wallet_address: &str,
        amount: i64,
    ) -> DomainResult<Option<(i64, i64)>> {
        let tx = self.db.begin_scoped().await?;
        let tx_repo = self.with_db(tx.clone());

        let new_bal = match tx_repo.atomic_debit_member_coins(member_id, amount).await {
            Ok(Some(b)) => b,
            Ok(None) => {
                let _ = tx.rollback_scoped().await;
                return Ok(None);
            }
            Err(e) => {
                let _ = tx.rollback_scoped().await;
                return Err(e);
            }
        };

        if let Err(e) = tx_repo.update_member_step(member_id, None, None).await {
            let _ = tx.rollback_scoped().await;
            return Err(e);
        }
        let claim_id = match tx_repo
            .insert_airdrop_claim(bot_id, member_id, wallet_address, amount)
            .await
        {
            Ok(id) => id,
            Err(e) => {
                let _ = tx.rollback_scoped().await;
                return Err(e);
            }
        };

        tx.commit_scoped().await?;
        Ok(Some((claim_id, new_bal)))
    }

    pub async fn insert_bot_support_message(
        &self,
        bot_id: i64,
        member_id: i64,
        sender_role: &str,
        body: &str,
    ) -> DomainResult<i64> {
        let now = Utc::now();
        self.db
            .insert_returning_id(
                "INSERT INTO bot_support_messages (bot_id, bot_member_id, sender_role, body, is_read, created_at, updated_at) \
                 VALUES (?, ?, ?, ?, ?, ?, ?)",
                vec![
                    bot_id.into(),
                    member_id.into(),
                    sender_role.into(),
                    body.into(),
                    false.into(),
                    now.into(),
                    now.into(),
                ],
            )
            .await
    }

    pub async fn insert_airdrop_claim(
        &self,
        bot_id: i64,
        member_id: i64,
        wallet_address: &str,
        amount: i64,
    ) -> DomainResult<i64> {
        let now = Utc::now();
        self.db
            .insert_returning_id(
                "INSERT INTO airdrop_claims (bot_id, bot_member_id, wallet_address, amount, status, created_at, updated_at) \
                 VALUES (?, ?, ?, ?, 'pending', ?, ?)",
                vec![
                    bot_id.into(),
                    member_id.into(),
                    wallet_address.into(),
                    amount.into(),
                    now.into(),
                    now.into(),
                ],
            )
            .await
    }

    /// Driver-explicit lookup of KV entry (fixes silent MySQL 8 `"key"` string-literal bug!).
    pub async fn lookup_kv_entry(
        &self,
        bot_id: i64,
        member_id: i64,
        key: &str,
    ) -> DomainResult<Option<BotKvEntry>> {
        let kcol = self.db.key_col();
        let sql = format!(
            "SELECT * FROM bot_kv_entries \
             WHERE bot_id = ? AND {kcol} = ? AND (scope = 'global' OR bot_member_id = ?) \
             ORDER BY CASE WHEN bot_member_id IS NOT NULL THEN 0 ELSE 1 END ASC \
             LIMIT 1"
        );
        let row = self
            .db
            .fetch_optional(&sql, vec![bot_id.into(), key.into(), member_id.into()])
            .await?;

        Ok(row.map(|r| BotKvEntry {
            id: r.get_i64("id"),
            bot_id: r.get_i64("bot_id"),
            scope: r.get_str("scope"),
            key: r.get_str("key"),
            bot_member_id: r.get_opt_i64("bot_member_id"),
            value: r.get_opt_str("value"),
            numeric_value: r.get_i64("numeric_value"),
        }))
    }

    async fn try_update_kv_entry(
        &self,
        bot_id: i64,
        scope: &str,
        key: &str,
        target_member_id: Option<i64>,
        delta: i64,
        now: DateTime<Utc>,
    ) -> DomainResult<Option<i64>> {
        let kcol = self.db.key_col();
        let cast_type = if self.db.is_mysql() { "CHAR" } else { "TEXT" };
        // IMPORTANT (MySQL 8.4): SET assignments evaluate left-to-right!
        // Always assign `value = CAST(numeric_value + ? AS CHAR)` BEFORE `numeric_value = numeric_value + ?`
        // so `value` stores `old + delta` (never `old + 2*delta`). SQLite & PostgreSQL evaluate RHS from the pre-update row,
        // so this ordering is 100% consistent across SQLite, MySQL 8.4, and PostgreSQL 16.
        let updated = match target_member_id {
            Some(mid) => {
                let q = format!(
                    "UPDATE bot_kv_entries \
                     SET value = CAST(numeric_value + ? AS {cast_type}), numeric_value = numeric_value + ?, updated_at = ? \
                     WHERE bot_id = ? AND scope = ? AND {kcol} = ? AND bot_member_id = ?"
                );
                self.db
                    .execute(
                        &q,
                        vec![
                            delta.into(),
                            delta.into(),
                            now.into(),
                            bot_id.into(),
                            scope.into(),
                            key.into(),
                            mid.into(),
                        ],
                    )
                    .await?
            }
            None => {
                let q = format!(
                    "UPDATE bot_kv_entries \
                     SET value = CAST(numeric_value + ? AS {cast_type}), numeric_value = numeric_value + ?, updated_at = ? \
                     WHERE bot_id = ? AND scope = ? AND {kcol} = ? AND bot_member_id IS NULL"
                );
                self.db
                    .execute(
                        &q,
                        vec![
                            delta.into(),
                            delta.into(),
                            now.into(),
                            bot_id.into(),
                            scope.into(),
                            key.into(),
                        ],
                    )
                    .await?
            }
        };

        if updated == 0 {
            return Ok(None);
        }

        let read_q = match target_member_id {
            Some(_) => format!(
                "SELECT numeric_value FROM bot_kv_entries WHERE bot_id = ? AND scope = ? AND {kcol} = ? AND bot_member_id = ? LIMIT 1"
            ),
            None => format!(
                "SELECT numeric_value FROM bot_kv_entries WHERE bot_id = ? AND scope = ? AND {kcol} = ? AND bot_member_id IS NULL LIMIT 1"
            ),
        };
        let args = match target_member_id {
            Some(mid) => vec![bot_id.into(), scope.into(), key.into(), mid.into()],
            None => vec![bot_id.into(), scope.into(), key.into()],
        };
        let row = self.db.fetch_optional(&read_q, args).await?;
        Ok(Some(
            row.map(|r| r.get_i64("numeric_value")).unwrap_or(delta),
        ))
    }

    pub async fn increment_kv_entry(
        &self,
        bot_id: i64,
        scope: &str,
        key: &str,
        target_member_id: Option<i64>,
        delta: i64,
    ) -> DomainResult<i64> {
        let now = Utc::now();
        let kcol = self.db.key_col();
        let scope_key = target_member_id.unwrap_or(0);

        // 1. Try atomic update first
        if let Some(val) = self
            .try_update_kv_entry(bot_id, scope, key, target_member_id, delta, now)
            .await?
        {
            return Ok(val);
        }

        // 2. Insert new row safely without aborting enclosing PG transactions (`ON CONFLICT DO NOTHING` / `INSERT IGNORE`).
        // Wrap the `member_scope_key` insert in a savepoint if already inside a transaction so legacy SQLite fixtures
        // without `member_scope_key` can fall back cleanly.
        let ins_with_scope_key = if self.db.is_mysql() {
            format!(
                "INSERT IGNORE INTO bot_kv_entries (bot_id, scope, {kcol}, bot_member_id, member_scope_key, value, numeric_value, created_at, updated_at) \
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)"
            )
        } else {
            format!(
                "INSERT INTO bot_kv_entries (bot_id, scope, {kcol}, bot_member_id, member_scope_key, value, numeric_value, created_at, updated_at) \
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING"
            )
        };

        let ins_attempt = if self.db.is_in_transaction() {
            let sp = self.db.begin_scoped().await?;
            match sp
                .execute(
                    &ins_with_scope_key,
                    vec![
                        bot_id.into(),
                        scope.into(),
                        key.into(),
                        DbArg::OptI64(target_member_id),
                        scope_key.into(),
                        delta.to_string().into(),
                        delta.into(),
                        now.into(),
                        now.into(),
                    ],
                )
                .await
            {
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
            self.db
                .execute(
                    &ins_with_scope_key,
                    vec![
                        bot_id.into(),
                        scope.into(),
                        key.into(),
                        DbArg::OptI64(target_member_id),
                        scope_key.into(),
                        delta.to_string().into(),
                        delta.into(),
                        now.into(),
                        now.into(),
                    ],
                )
                .await
        };

        match ins_attempt {
            Ok(rows) if rows > 0 => Ok(delta),
            Ok(_) => {
                // Concurrent insert won — retry full atomic update (both `value` and `numeric_value`) and return real value
                if let Some(val) = self
                    .try_update_kv_entry(bot_id, scope, key, target_member_id, delta, now)
                    .await?
                {
                    return Ok(val);
                }
                Ok(delta)
            }
            Err(e) => {
                let msg = e.to_string().to_ascii_lowercase();
                if msg.contains("member_scope_key")
                    || msg.contains("no column")
                    || msg.contains("unknown column")
                {
                    // Fallback for pre-migration SQLite fixtures without `member_scope_key`
                    let ins_legacy = if self.db.is_mysql() {
                        format!(
                            "INSERT IGNORE INTO bot_kv_entries (bot_id, scope, {kcol}, bot_member_id, value, numeric_value, created_at, updated_at) \
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?)"
                        )
                    } else {
                        format!(
                            "INSERT INTO bot_kv_entries (bot_id, scope, {kcol}, bot_member_id, value, numeric_value, created_at, updated_at) \
                             VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT DO NOTHING"
                        )
                    };
                    let rows = self
                        .db
                        .execute(
                            &ins_legacy,
                            vec![
                                bot_id.into(),
                                scope.into(),
                                key.into(),
                                DbArg::OptI64(target_member_id),
                                delta.to_string().into(),
                                delta.into(),
                                now.into(),
                                now.into(),
                            ],
                        )
                        .await?;
                    if rows > 0 {
                        return Ok(delta);
                    }
                    if let Some(val) = self
                        .try_update_kv_entry(bot_id, scope, key, target_member_id, delta, now)
                        .await?
                    {
                        return Ok(val);
                    }
                    Ok(delta)
                } else {
                    Err(e)
                }
            }
        }
    }

    pub async fn top_bot_members(
        &self,
        bot_id: i64,
        metric: &str,
        limit: i64,
    ) -> DomainResult<Vec<BotMember>> {
        let col = if metric == "score" { "score" } else { "coins" };
        let sql = format!(
            "SELECT * FROM bot_members WHERE bot_id = ? ORDER BY {col} DESC, id ASC LIMIT ?"
        );
        let rows = self
            .db
            .fetch_all(&sql, vec![bot_id.into(), limit.into()])
            .await?;
        Ok(rows.iter().map(map_member).collect())
    }

    pub async fn bot_member_stats(&self, bot_id: i64) -> DomainResult<BotMemberStats> {
        let sum_coins = self.db.cast_sum_expr("coins");
        let sum_refs = self.db.cast_sum_expr("referrals_count");
        let sql = format!(
            "SELECT COUNT(*) AS mem_count, {sum_coins} AS total_coins, {sum_refs} AS total_refs \
             FROM bot_members WHERE bot_id = ?"
        );
        let row = self.db.fetch_optional(&sql, vec![bot_id.into()]).await?;
        Ok(match row {
            Some(r) => BotMemberStats {
                mem_count: r.get_i64("mem_count"),
                total_coins: r.get_i64("total_coins"),
                total_refs: r.get_i64("total_refs"),
            },
            None => BotMemberStats {
                mem_count: 0,
                total_coins: 0,
                total_refs: 0,
            },
        })
    }

    pub async fn update_lock_invite_link(
        &self,
        lock_id: i64,
        bot_id: Option<i64>,
        invite_link: &str,
    ) -> DomainResult<()> {
        let now = Utc::now();
        self.db
            .execute(
                "UPDATE lock_channels SET invite_link = ?, updated_at = ? WHERE id = ?",
                vec![invite_link.into(), now.into(), lock_id.into()],
            )
            .await?;
        self.cache.invalidate_locks(bot_id);
        Ok(())
    }
}
