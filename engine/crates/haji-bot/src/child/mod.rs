pub mod gates;
pub mod menu;
pub mod moderation;
pub mod nodes;
pub mod steps;
pub mod template;

use chrono::Utc;
use haji_domain::models::{BotMember, ManagedBot};
use haji_domain::telegram::{TelegramUpdate, UpdateKind};
use haji_domain::text::{
    case_insensitive_contains, escape_html, number_format, strip_legacy_prefix,
};
use haji_infra::ai::AiClient;
use haji_infra::db::pool::log_db_warn;
use haji_infra::db::Repository;
use haji_infra::feeds::FeedClient;
use haji_infra::telegram::TelegramApi;
use serde_json::Value;

use crate::config::BotRuntimeConfig;
use crate::delivery::MediaDelivery;

use self::gates::{bot_join_ok, check_security_gates, send_join_prompt, GateOutcome};
use self::menu::build_reply_keyboard;
use self::moderation::handle_group_message;
use self::template::fill_child_text;

/// High-concurrency Rust Child Bot Engine (replaces the legacy 1,297-line PHP `ChildBotDispatcher`).
#[derive(Clone)]
pub struct ChildBotEngine {
    pub repo: Repository,
    pub config: BotRuntimeConfig,
    pub delivery: MediaDelivery,
    pub feeds: FeedClient,
    pub ai: AiClient,
}

impl ChildBotEngine {
    pub fn new(
        repo: Repository,
        config: BotRuntimeConfig,
        feeds: FeedClient,
        ai: AiClient,
    ) -> Self {
        let delivery = MediaDelivery::new(repo.clone(), config.clone());
        Self {
            repo,
            config,
            delivery,
            feeds,
            ai,
        }
    }

    /// Dispatches a Child Bot update. Returns `false` if a transient database error prevented processing.
    pub async fn dispatch(
        &self,
        bot: &ManagedBot,
        tg: &TelegramApi,
        raw_update: serde_json::Value,
    ) -> bool {
        let up = TelegramUpdate::from_value(raw_update);
        if up.kind == UpdateKind::Empty || up.from_id <= 0 {
            return true;
        }

        let tg = tg.clone().with_defaults(up.chat_id, up.callback_id.clone());

        if !bot.is_active {
            if up.is_private() {
                if up.kind == UpdateKind::Callback {
                    tg.answer_callback_query(Some("⏸ این ربات غیرفعال است."), true, None)
                        .await;
                } else {
                    tg.send_message(
                        "⏸ این ربات در حال حاضر توسط مدیر خود غیرفعال شده است.",
                        None,
                        None,
                        None,
                    )
                    .await;
                }
            }
            return true;
        }

        let (mut member, was_created) = match self
            .repo
            .find_or_create_member(bot, up.from_id, &up.first_name, up.username.as_deref())
            .await
        {
            Ok(m) => m,
            Err(e) => {
                log_db_warn("child.find_or_create_member", &e);
                return false;
            }
        };

        if member.is_banned {
            if up.is_private() {
                if up.kind == UpdateKind::Callback {
                    tg.answer_callback_query(Some("⛔ دسترسی شما مسدود شده است."), true, None)
                        .await;
                } else {
                    tg.send_message("⛔ دسترسی شما به این ربات مسدود شده است.", None, None, None)
                        .await;
                }
            }
            return true;
        }

        // Debounced `last_update_at` write (at most once per 60s per bot)
        if !tg.is_sandbox() && self.repo.cache.should_touch_last_update(bot.id) {
            if let Err(e) = self.repo.touch_bot_last_update(bot.id, Utc::now()).await {
                log_db_warn("child.touch_last_update", &e);
            }
        }

        // Lock-free fixed-window flood guard for private chats
        if up.is_private() && self.is_child_flooded(bot, &member, &tg, &up).await {
            return true;
        }

        match up.kind {
            UpdateKind::Callback => {
                self.handle_callback(&tg, bot, &mut member, &up).await;
            }
            UpdateKind::Message => {
                if matches!(up.chat_type.as_str(), "group" | "supergroup") {
                    if handle_group_message(&self.repo, &tg, bot, &mut member, &up).await {
                        return true;
                    }
                    // In groups, ignore edited messages and non-command chatter (no fallback/keyboard spam!)
                    if up.is_edited {
                        return true;
                    }
                    self.handle_group_command_or_keyword(&tg, bot, &mut member, &up)
                        .await;
                    return true;
                }
                if up.is_edited {
                    return true;
                }
                self.handle_message(&tg, bot, &mut member, &up, was_created)
                    .await;
            }
            _ => {}
        }
        true
    }

    async fn is_child_flooded(
        &self,
        bot: &ManagedBot,
        member: &BotMember,
        tg: &TelegramApi,
        up: &TelegramUpdate,
    ) -> bool {
        // Parity fix: Laravel MultiBotService writes `settings.antispam`; support both keys
        let antispam_on = bot
            .settings
            .get("antispam")
            .or_else(|| bot.settings.get("antispam_enabled"))
            .map(|v| match v {
                Value::Bool(b) => *b,
                Value::Number(n) => n.as_i64().unwrap_or(1) != 0,
                Value::String(s) => {
                    matches!(s.to_lowercase().as_str(), "1" | "true" | "on" | "yes")
                }
                _ => true,
            })
            .unwrap_or(true);

        if !antispam_on || matches!(member.role.as_str(), "owner" | "admin") {
            return false;
        }
        let default_limit = if self.config.antispam_test_relaxed || tg.is_sandbox() {
            20
        } else {
            8
        };
        let limit = bot.setting_i64("antispam_max_per_5s", default_limit).max(3) as u32;
        let count = self
            .repo
            .cache
            .record_flood_hit(bot.id, member.user_telegram_id, 5);
        if count > limit {
            if up.kind == UpdateKind::Callback {
                tg.answer_callback_query(Some("⏱ لطفاً کمی آهسته‌تر تلاش کنید."), true, None)
                    .await;
            } else if count == limit + 1 {
                tg.send_message("⏱ لطفاً کمی آهسته‌تر پیام ارسال کنید.", None, None, None)
                    .await;
            }
            return true;
        }
        false
    }

    /// In groups/supergroups, respond ONLY to explicit targeted `/cmd` or active keyword triggers (never fallback spam).
    async fn handle_group_command_or_keyword(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &mut BotMember,
        up: &TelegramUpdate,
    ) {
        if !up.command.is_empty() && !up.is_command_for(&bot.username) {
            return;
        }
        let active_nodes = self
            .repo
            .active_nodes_cached(bot.id)
            .await
            .unwrap_or_default();
        if !up.command.is_empty() {
            if let Some(cmd_node) = active_nodes.iter().find(|n| {
                n.node_type == "command"
                    && n.trigger_value
                        .as_deref()
                        .map(|t| t.trim().trim_start_matches('/').to_lowercase())
                        .as_deref()
                        == Some(up.command.as_str())
            }) {
                self.execute_node(tg, bot, member, up, cmd_node, false, false)
                    .await;
            }
            return;
        }
        let text = up.text.trim();
        if !text.is_empty() {
            if let Some(kw_node) = active_nodes.iter().find(|n| {
                n.node_type == "keyword"
                    && n.trigger_value
                        .as_deref()
                        .map(|kw| !kw.is_empty() && case_insensitive_contains(text, kw))
                        .unwrap_or(false)
            }) {
                self.execute_node(tg, bot, member, up, kw_node, false, false)
                    .await;
            }
        }
    }

    async fn try_credit_referral(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &mut BotMember,
        ref_tg_id: i64,
    ) {
        if ref_tg_id <= 0
            || ref_tg_id == member.user_telegram_id
            || member.referred_by_tg_id.is_some()
        {
            return;
        }
        let reward = bot.setting_i64("coin_referral", 10).max(1);
        if self
            .repo
            .credit_member_referral(bot.id, member.id, ref_tg_id, reward)
            .await
            .unwrap_or(false)
        {
            member.referred_by_tg_id = Some(ref_tg_id);
            let safe_bot = escape_html(&bot.name);
            tg.send_message(
                &format!(
                    "🎉 یک کاربر جدید با لینک دعوت شما وارد <b>{safe_bot}</b> شد و {} سکه پاداش گرفتید!",
                    number_format(reward)
                ),
                None,
                None,
                Some(ref_tg_id),
            )
            .await;
        }
    }

    /// Resume a deferred deep-link download (`dl:{code}`) or referral (`ref:{id}`) preserved across Captcha/Phone gates.
    async fn execute_pending_after_gate(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &mut BotMember,
        up: &TelegramUpdate,
        pending: Option<String>,
    ) {
        if let Some(p) = pending {
            if let Some(code) = p.strip_prefix("dl:") {
                if !code.is_empty() {
                    if !bot_join_ok(&self.repo, tg, bot, up.from_id, false).await {
                        send_join_prompt(&self.repo, tg, bot, &format!("cjoin|dl:{code}")).await;
                        return;
                    }
                    self.deliver_child_bundle(tg, bot, member, up, code).await;
                    return;
                }
            }
            if let Some(ref_str) = p.strip_prefix("ref:") {
                if let Ok(ref_id) = ref_str.parse::<i64>() {
                    self.try_credit_referral(tg, bot, member, ref_id).await;
                }
            }
        }
        self.send_menu(tg, bot, member, up, None, false, None).await;
    }

    async fn handle_callback(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &mut BotMember,
        up: &TelegramUpdate,
    ) {
        let prefix = up.cb_prefix();
        let arg = up.cb_arg();
        let nodes = self
            .repo
            .active_nodes_cached(bot.id)
            .await
            .unwrap_or_default();

        // SECURITY: Enforce force-join and captcha/phone gates on all private callbacks except `cjoin`!
        if up.is_private() && prefix != "cjoin" {
            if !bot_join_ok(&self.repo, tg, bot, up.from_id, false).await {
                tg.answer_callback_query(
                    Some("🔐 ابتدا در کانال‌های مورد نیاز عضو شوید."),
                    true,
                    None,
                )
                .await;
                send_join_prompt(&self.repo, tg, bot, &format!("cjoin|{arg}")).await;
                return;
            }
            if (bot.setting_bool("captcha_enabled", false) && member.captcha_verified_at.is_none())
                || (bot.setting_bool("phone_lock_enabled", false)
                    && member.phone_verified_at.is_none())
            {
                tg.answer_callback_query(
                    Some("🔐 ابتدا مراحل احراز هویت ربات را تکمیل کنید."),
                    true,
                    None,
                )
                .await;
                let _ = check_security_gates(&self.repo, tg, bot, member, up, None).await;
                return;
            }
        }

        match prefix {
            "cjoin" => {
                if !bot_join_ok(&self.repo, tg, bot, up.from_id, true).await {
                    tg.answer_callback_query(
                        Some("❌ هنوز عضو تمام کانال‌های مورد نیاز نشده‌اید."),
                        true,
                        None,
                    )
                    .await;
                    return;
                }
                tg.answer_callback_query(Some("✅ عضویت تایید شد!"), false, None)
                    .await;
                if let Some(mid) = up.message_id {
                    tg.delete_message(mid, None).await;
                }

                // Preserve deferred `dl:...` or `ref:...` across Captcha/Phone gates!
                let pending_for_gate = if arg.starts_with("dl:") || arg.starts_with("ref:") {
                    Some(arg)
                } else {
                    None
                };

                // Enforce captcha/phone gates before resuming deferred action after join
                if up.is_private() {
                    match check_security_gates(&self.repo, tg, bot, member, up, pending_for_gate)
                        .await
                    {
                        GateOutcome::Blocked => return,
                        GateOutcome::Passed | GateOutcome::Verified(_) => {}
                    }
                }

                if let Some(code) = arg.strip_prefix("dl:") {
                    if !code.is_empty() {
                        self.deliver_child_bundle(tg, bot, member, up, code).await;
                        return;
                    }
                }
                if let Some(ref_str) = arg.strip_prefix("ref:") {
                    if let Ok(ref_id) = ref_str.parse::<i64>() {
                        self.try_credit_referral(tg, bot, member, ref_id).await;
                    }
                } else if let Ok(nid) = arg.parse::<i64>() {
                    if let Some(node) = nodes.iter().find(|n| n.id == nid) {
                        self.execute_node(tg, bot, member, up, node, false, false)
                            .await;
                        return;
                    }
                }
                self.send_menu(tg, bot, member, up, None, false, None).await;
            }
            "cnode" => {
                let nid = arg.parse::<i64>().unwrap_or(0);
                let Some(node) = nodes.iter().find(|n| n.id == nid) else {
                    tg.answer_callback_query(Some("❌ این دکمه غیرفعال شده است."), true, None)
                        .await;
                    return;
                };
                tg.answer_callback_query(None, false, None).await;
                self.execute_node(tg, bot, member, up, node, true, false)
                    .await;
            }
            "cback" => {
                tg.answer_callback_query(None, false, None).await;
                let parent_id = arg.parse::<i64>().ok();
                self.send_menu(tg, bot, member, up, parent_id, true, None)
                    .await;
            }
            "cwheel" => {
                tg.answer_callback_query(None, false, None).await;
                self.spin_member_wheel(tg, bot, member).await;
            }
            _ => {
                tg.answer_callback_query(None, false, None).await;
            }
        }
    }

    async fn handle_message(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &mut BotMember,
        up: &TelegramUpdate,
        was_created: bool,
    ) {
        if !up.command.is_empty() && !up.is_command_for(&bot.username) {
            return;
        }

        if up.command == "start" {
            member.step = None;
            member.step_payload = None;
            member.current_menu_id = None;
            if let Err(e) = self
                .repo
                .update_member_menu(member.id, None, None, None)
                .await
            {
                log_db_warn("child.start.reset_menu", &e);
            }

            let payload = up.command_payload.as_str();
            let pending_ref = payload
                .strip_prefix("ref_")
                .filter(|_| was_created && member.referred_by_tg_id.is_none())
                .and_then(|s| s.parse::<i64>().ok())
                .filter(|&id| id > 0 && id != member.user_telegram_id);

            let pending_dl = if pending_ref.is_none() && !payload.is_empty() {
                let code = strip_legacy_prefix(payload, &self.config.legacy_prefixes);
                if !code.is_empty() {
                    Some(code.to_string())
                } else {
                    None
                }
            } else {
                None
            };

            // SECURITY: Force-join MUST run BEFORE bundle delivery and referral crediting!
            if !bot_join_ok(&self.repo, tg, bot, up.from_id, false).await {
                let cb = if let Some(ref code) = pending_dl {
                    format!("cjoin|dl:{code}")
                } else if let Some(ref_id) = pending_ref {
                    format!("cjoin|ref:{ref_id}")
                } else {
                    "cjoin|".to_string()
                };
                send_join_prompt(&self.repo, tg, bot, &cb).await;
                return;
            }

            // SECURITY: Captcha & Phone gates MUST run BEFORE bundle delivery and referral crediting,
            // while preserving pending referral/download payloads until verification completes!
            let pending_for_gate = if let Some(ref code) = pending_dl {
                Some(format!("dl:{code}"))
            } else {
                pending_ref.map(|ref_id| format!("ref:{ref_id}"))
            };
            match check_security_gates(&self.repo, tg, bot, member, up, pending_for_gate.as_deref())
                .await
            {
                GateOutcome::Blocked => return,
                GateOutcome::Passed | GateOutcome::Verified(_) => {}
            }

            if let Some(ref_id) = pending_ref {
                self.try_credit_referral(tg, bot, member, ref_id).await;
            }

            if let Some(code) = pending_dl {
                self.deliver_child_bundle(tg, bot, member, up, &code).await;
                return;
            }

            self.send_menu(tg, bot, member, up, None, false, None).await;
            return;
        }

        if up.is_private() {
            match check_security_gates(&self.repo, tg, bot, member, up, None).await {
                GateOutcome::Blocked => return,
                GateOutcome::Verified(pending) => {
                    self.execute_pending_after_gate(tg, bot, member, up, pending)
                        .await;
                    return;
                }
                GateOutcome::Passed => {}
            }
        }

        // Enforce force-join on all commands (/coins, /help, custom /cmd)
        if !up.command.is_empty()
            && up.is_private()
            && !bot_join_ok(&self.repo, tg, bot, up.from_id, false).await
        {
            send_join_prompt(&self.repo, tg, bot, "cjoin|").await;
            return;
        }

        if up.command == "coins" {
            self.send_coins_card(tg, bot, member).await;
            return;
        }

        let active_nodes = self
            .repo
            .active_nodes_cached(bot.id)
            .await
            .unwrap_or_default();

        if !up.command.is_empty() {
            if let Some(cmd_node) = active_nodes.iter().find(|n| {
                n.node_type == "command"
                    && n.trigger_value
                        .as_deref()
                        .map(|t| t.trim().trim_start_matches('/').to_lowercase())
                        .as_deref()
                        == Some(up.command.as_str())
            }) {
                self.execute_node(tg, bot, member, up, cmd_node, false, false)
                    .await;
                return;
            }

            if up.command == "help" {
                self.send_child_help(tg, bot, member, &active_nodes).await;
                return;
            }
        }

        let text = up.text.as_str();
        if text == "🏠 منوی اصلی" || text == "🔙" {
            member.step = None;
            member.step_payload = None;
            member.current_menu_id = None;
            if let Err(e) = self
                .repo
                .update_member_menu(member.id, None, None, None)
                .await
            {
                log_db_warn("child.home.reset_menu", &e);
            }
            self.send_menu(tg, bot, member, up, None, false, None).await;
            return;
        }

        if text == "↪ بازگشت به منوی قبل" || text == "🔙 بازگشت" {
            member.step = None;
            member.step_payload = None;
            let parent_id = member
                .current_menu_id
                .and_then(|cid| active_nodes.iter().find(|n| n.id == cid))
                .and_then(|n| n.parent_id);
            self.send_menu(tg, bot, member, up, parent_id, false, None)
                .await;
            return;
        }

        if self.handle_interactive_steps(tg, bot, member, up).await {
            return;
        }

        if self.handle_utility_text(tg, up).await {
            return;
        }

        // Match reply button (prefer current submenu, fallback global) then keyword trigger
        let matched = active_nodes
            .iter()
            .find(|n| {
                n.display_mode == "reply"
                    && n.title == text
                    && n.parent_id == member.current_menu_id
            })
            .or_else(|| {
                active_nodes
                    .iter()
                    .find(|n| n.display_mode == "reply" && n.title == text)
            })
            .or_else(|| {
                if text.is_empty() {
                    None
                } else {
                    active_nodes.iter().find(|n| {
                        n.node_type == "keyword"
                            && n.trigger_value
                                .as_deref()
                                .map(|kw| !kw.is_empty() && case_insensitive_contains(text, kw))
                                .unwrap_or(false)
                    })
                }
            });

        if let Some(node) = matched {
            if !bot_join_ok(&self.repo, tg, bot, up.from_id, false).await {
                send_join_prompt(&self.repo, tg, bot, &format!("cjoin|{}", node.id)).await;
                return;
            }
            self.execute_node(tg, bot, member, up, node, false, false)
                .await;
            return;
        }

        if let Some(fallback) = bot
            .fallback_text
            .as_deref()
            .map(str::trim)
            .filter(|s| !s.is_empty())
        {
            let rendered =
                fill_child_text(&self.repo, &self.config.site_url, bot, member, up, fallback).await;
            let kb = build_reply_keyboard(&active_nodes, member.current_menu_id);
            tg.send_message(&rendered, Some(&kb), None, None).await;
        }
    }

    async fn send_child_help(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &BotMember,
        nodes: &[haji_domain::models::BotNode],
    ) {
        let safe_name = escape_html(&bot.name);
        let mut lines = vec![
            format!("📖 <b>راهنمای {safe_name}</b>"),
            String::new(),
            "• <code>/start</code> — بازگشت به منوی اصلی ربات".to_string(),
            "• <code>/coins</code> — مشاهدهٔ موجودی سکه، لینک دعوت و گردونهٔ شانس".to_string(),
            "• <code>/help</code> — نمایش همین راهنما".to_string(),
        ];

        let custom_cmds: Vec<_> = nodes
            .iter()
            .filter(|n| {
                n.node_type == "command"
                    && n.trigger_value
                        .as_deref()
                        .map(|s| !s.is_empty())
                        .unwrap_or(false)
            })
            .take(8)
            .collect();

        if !custom_cmds.is_empty() {
            lines.push(String::new());
            lines.push("✨ <b>دستورهای ویژهٔ این ربات:</b>".to_string());
            for cmd in custom_cmds {
                let trig = escape_html(
                    cmd.trigger_value
                        .as_deref()
                        .unwrap_or("")
                        .trim_start_matches('/'),
                );
                let title = escape_html(&cmd.title);
                lines.push(format!("• <code>/{trig}</code> — {title}"));
            }
        }

        let kb = build_reply_keyboard(nodes, member.current_menu_id);
        tg.send_message(&lines.join("\n"), Some(&kb), None, None)
            .await;
    }
}
