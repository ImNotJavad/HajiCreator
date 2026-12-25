use std::collections::BTreeMap;
use std::sync::OnceLock;

use chrono::{Duration, Utc};
use haji_domain::crypto::md5_hex;
use haji_domain::jalali::{now_time_tehran, today_tehran};
use haji_domain::models::{BotFlow, MediaBundle, MediaItem, User};
use haji_domain::telegram::{Keyboards, TelegramUpdate, UpdateKind};
use haji_domain::text::{
    case_insensitive_contains, escape_html, number_format, strip_legacy_prefix,
};
use haji_infra::db::pool::log_db_warn;
use haji_infra::db::Repository;
use haji_infra::telegram::TelegramApi;
use regex::{Captures, Regex};
use serde_json::{json, Map, Value};

use crate::config::BotRuntimeConfig;
use crate::delivery::MediaDelivery;

/// High-performance Rust Master Bot Engine (handles `/bot/webhook` and Master Simulator).
#[derive(Clone)]
pub struct MasterBotEngine {
    pub repo: Repository,
    pub config: BotRuntimeConfig,
    pub delivery: MediaDelivery,
}

impl MasterBotEngine {
    pub fn new(repo: Repository, config: BotRuntimeConfig) -> Self {
        let delivery = MediaDelivery::new(repo.clone(), config.clone());
        Self {
            repo,
            config,
            delivery,
        }
    }

    /// Dispatches a Master Bot update. Returns `false` if a transient database error prevented processing
    /// (signaling the webhook handler to unmark update deduplication and return 503 for Telegram retry).
    pub async fn dispatch(&self, tg: &TelegramApi, raw_update: Value) -> bool {
        let up = TelegramUpdate::from_value(raw_update);
        if matches!(up.kind, UpdateKind::Empty | UpdateKind::MyChatMember) {
            return true;
        }
        let tg = tg.clone().with_defaults(up.chat_id, up.callback_id.clone());

        // Avoid creating ghost user records on `chat_member` updates for non-existent users
        if up.kind == UpdateKind::ChatMember {
            let user = if up.from_id > 0 {
                self.repo
                    .find_user_by_tg_id(up.from_id)
                    .await
                    .ok()
                    .flatten()
            } else {
                None
            };
            self.handle_leave(&tg, user.as_ref(), &up).await;
            return true;
        }

        let mut user = if up.from_id > 0 {
            match self
                .repo
                .find_or_create_telegram_user(
                    up.from_id,
                    &up.first_name,
                    up.username.as_deref(),
                    self.config.owner_id,
                    &self.config.admin_ids,
                )
                .await
            {
                Ok(u) => Some(u),
                Err(e) => {
                    log_db_warn("master.find_or_create_user", &e);
                    return false;
                }
            }
        } else {
            None
        };

        // 1. Guard: noop, private-chat enforcement, off mode, ban, temp-ban, antispam
        if !self.run_guard(&tg, user.as_mut(), &up).await {
            return true;
        }

        match up.kind {
            UpdateKind::InlineQuery => {
                self.handle_inline_search(&tg, user.as_ref(), &up).await;
            }
            UpdateKind::Callback => {
                self.handle_callback(&tg, user.as_mut(), &up).await;
            }
            UpdateKind::Message => {
                if up.is_edited {
                    return true;
                }
                self.handle_message(&tg, user.as_mut(), &up).await;
            }
            UpdateKind::ChatMember | UpdateKind::MyChatMember | UpdateKind::Empty => {}
        }
        true
    }

    async fn run_guard(
        &self,
        tg: &TelegramApi,
        user: Option<&mut User>,
        up: &TelegramUpdate,
    ) -> bool {
        if up.kind == UpdateKind::Callback && up.callback_data == "noop" {
            tg.answer_callback_query(None, false, None).await;
            return false;
        }

        if up.kind == UpdateKind::InlineQuery || !up.is_interactive() {
            return true;
        }

        // SECURITY: Enforce private-chat restriction BEFORE admin bypass so admin `/weblogin` OTPs
        // or privileged commands can NEVER be triggered or leaked in public groups/supergroups!
        if !up.is_private() {
            return false;
        }

        let is_admin = user.as_ref().map(|u| u.is_admin()).unwrap_or(false);
        if is_admin {
            return true;
        }

        let status = self
            .repo
            .setting_raw("status", "on")
            .await
            .unwrap_or_else(|_| "on".to_string());
        if status == "off" {
            let off_text = self
                .repo
                .setting_raw("off_text", &self.config.default_off_text)
                .await
                .unwrap_or_else(|_| self.config.default_off_text.clone());
            if up.kind == UpdateKind::Callback {
                tg.answer_callback_query(Some("🛠 ربات موقتاً در دسترس نیست."), true, None)
                    .await;
            } else {
                tg.send_message(&off_text, None, None, None).await;
            }
            return false;
        }

        if let Some(u) = user {
            if u.is_banned {
                if up.kind == UpdateKind::Callback {
                    tg.answer_callback_query(Some("⛔ دسترسی شما مسدود شده است."), true, None)
                        .await;
                } else {
                    tg.send_message("⛔ دسترسی شما به این ربات مسدود شده است.", None, None, None)
                        .await;
                }
                return false;
            }
            let now = Utc::now();
            if u.is_temp_banned(now) {
                if up.kind == UpdateKind::Callback {
                    tg.answer_callback_query(
                        Some("⏳ دسترسی شما موقتاً محدود شده است."),
                        true,
                        None,
                    )
                    .await;
                }
                return false;
            }
            if self.repo.setting_is("antispam").await.unwrap_or(false) {
                let interval = self
                    .repo
                    .setting_int("antispam_time", 1)
                    .await
                    .unwrap_or(1)
                    .max(1);
                let ban_minutes = self.repo.setting_int("antispam_ban", 0).await.unwrap_or(0);
                if u.flood_until.map(|f| f > now).unwrap_or(false) {
                    let violations = u.violations + 1;
                    if violations >= 5 && ban_minutes > 0 {
                        u.violations = 0;
                        u.ban_until = Some(now + Duration::minutes(ban_minutes));
                        if let Err(e) = self.repo.update_user_state(u).await {
                            log_db_warn("master.antispam.temp_ban", &e);
                        }
                        if up.kind == UpdateKind::Callback {
                            tg.answer_callback_query(
                                Some(&format!(
                                    "⛔ محدودیت موقت {ban_minutes} دقیقه به دلیل اسپم."
                                )),
                                true,
                                None,
                            )
                            .await;
                        } else {
                            tg.send_message(
                                &format!(
                                    "⛔ به دلیل ارسال پیام‌های پیاپی، دسترسی شما به مدت {ban_minutes} دقیقه محدود شد."
                                ),
                                None,
                                None,
                                None,
                            )
                            .await;
                        }
                        return false;
                    }
                    u.violations = violations;
                    if let Err(e) = self.repo.update_user_state(u).await {
                        log_db_warn("master.antispam.violation", &e);
                    }
                    if up.kind == UpdateKind::Callback {
                        tg.answer_callback_query(Some("⏱ لطفاً کمی آهسته‌تر تلاش کنید."), false, None)
                            .await;
                    }
                    return false;
                }
                u.flood_until = Some(now + Duration::seconds(interval));
                u.violations = 0;
                if let Err(e) = self.repo.update_user_state(u).await {
                    log_db_warn("master.antispam.reset", &e);
                }
            }
        }

        true
    }

    async fn handle_leave(&self, tg: &TelegramApi, user: Option<&User>, up: &TelegramUpdate) {
        if !self.repo.setting_is("left_active").await.unwrap_or(false) {
            return;
        }
        // Only trigger when transitioning from active member to left
        let was_member = matches!(
            up.old_member_status.as_deref(),
            Some("member" | "restricted" | "administrator")
        );
        if !was_member || up.new_member_status.as_deref() != Some("left") {
            return;
        }
        let Some(u) = user else { return };
        let Some(tg_id) = u.telegram_id else { return };

        let Some(raw) = up.raw.get("chat_member") else {
            return;
        };
        let chat = raw.get("chat");
        let chat_id_str = up.chat_id.to_string();
        let username = chat
            .and_then(|c| c.get("username"))
            .and_then(Value::as_str)
            .unwrap_or("");
        let title = chat
            .and_then(|c| c.get("title"))
            .and_then(Value::as_str)
            .unwrap_or("");

        // Verify this chat is actually one of our configured Master join locks
        let locks = self
            .repo
            .active_join_locks_cached(None)
            .await
            .unwrap_or_default();
        let matches_lock = locks.iter().any(|l| {
            let norm = l.normalized_telegram_id();
            norm == chat_id_str
                || (!username.is_empty() && norm.eq_ignore_ascii_case(&format!("@{username}")))
        });
        if !matches_lock {
            return;
        }

        let channel_label = if !username.is_empty() {
            format!("@{}", escape_html(username))
        } else {
            escape_html(title)
        };
        let kb = if !username.is_empty() {
            Some(Keyboards::inline(vec![vec![json!({
                "text": "عضویت در کانال",
                "url": format!("https://t.me/{username}"),
            })]]))
        } else {
            None
        };
        let tpl = self
            .repo
            .setting_raw("lefts", &self.config.default_lefts_text)
            .await
            .unwrap_or_else(|_| self.config.default_lefts_text.clone());
        let text = self
            .fill_text(tg, &tpl, Some(u), &up.first_name)
            .await
            .replace("{CHANNEL}", &channel_label);
        tg.send_message(&text, kb.as_deref(), None, Some(tg_id))
            .await;
    }

    async fn handle_inline_search(
        &self,
        tg: &TelegramApi,
        user: Option<&User>,
        up: &TelegramUpdate,
    ) {
        let Some(qid) = up.inline_query_id.as_deref() else {
            return;
        };
        if !self.repo.setting_is("inline_search").await.unwrap_or(false) {
            tg.answer_inline_query(qid, &json!([]), true, Map::new())
                .await;
            return;
        }
        let is_admin = user.map(|u| u.is_admin()).unwrap_or(false);
        let status_off = self
            .repo
            .setting_raw("status", "on")
            .await
            .unwrap_or_default()
            == "off";
        let banned = user
            .map(|u| u.is_banned || u.is_temp_banned(Utc::now()))
            .unwrap_or(false);
        if !is_admin && (status_off || banned) {
            let mut extra = Map::new();
            extra.insert("cache_time".into(), json!(0));
            tg.answer_inline_query(qid, &json!([]), true, extra).await;
            return;
        }

        let bundles = self
            .repo
            .search_bundles_inline(&up.inline_query_text)
            .await
            .unwrap_or_default();
        let bot_username = self.bot_username(tg);
        let mut results: Vec<Value> = Vec::with_capacity(bundles.len());
        for (b, items) in bundles {
            let type_fa = items.first().map(|i| i.type_fa()).unwrap_or("فایل");
            let link = format!("https://t.me/{bot_username}?start=dl_{}", b.code);
            let safe_code = escape_html(&b.code);
            let display_title = b.display_title();
            let safe_title = escape_html(&display_title);
            let safe_link = escape_html(&link);
            let title = if items.len() > 1 {
                format!("📦 {display_title} ({} فایل)", items.len())
            } else {
                format!("📦 {display_title}")
            };
            let desc = format!("{type_fa} — 📥 {} دانلود", number_format(b.downloads_count));
            results.push(json!({
                "type": "article",
                "id": md5_hex(&b.code),
                "title": title,
                "description": desc,
                "input_message_content": {
                    "message_text": format!("🎬 <b>{safe_title}</b> (<code>{safe_code}</code>)\n🔗 دریافت: {safe_link}"),
                    "parse_mode": "HTML",
                    "disable_web_page_preview": true,
                }
            }));
        }

        let mut extra = Map::new();
        extra.insert("cache_time".into(), json!(10));
        if results.is_empty() {
            extra.insert("switch_pm_text".into(), json!("🔍 جستجو در ربات"));
            extra.insert("switch_pm_parameter".into(), json!("inline"));
        }
        tg.answer_inline_query(qid, &Value::Array(results), true, extra)
            .await;
    }

    async fn handle_callback(
        &self,
        tg: &TelegramApi,
        mut user: Option<&mut User>,
        up: &TelegramUpdate,
    ) {
        let prefix = up.cb_prefix();
        let arg = up.cb_arg();

        match prefix {
            "join" => {
                if !self.join_ok(tg, user.as_deref(), up.from_id, true).await {
                    tg.answer_callback_query(Some("⚠️ هنوز عضو تمام کانال‌ها نشده‌اید."), true, None)
                        .await;
                    let prompt = self
                        .join_prompt_text(tg, user.as_deref(), &up.first_name)
                        .await;
                    let kb = self.join_keyboard(tg, &format!("join|{arg}")).await;
                    tg.send_message(&prompt, Some(&kb), None, None).await;
                    return;
                }
                tg.answer_callback_query(Some("✅ عضویت شما تایید شد."), false, None)
                    .await;
                if let Some(mid) = up.message_id {
                    tg.delete_message(mid, None).await;
                }
                if !arg.is_empty() {
                    self.deliver_via_telegram(
                        tg,
                        user,
                        up.chat_id,
                        arg,
                        &up.first_name,
                        up.callback_id.as_deref(),
                    )
                    .await;
                } else {
                    let st = self.start_text(tg, user.as_deref(), &up.first_name).await;
                    let kb = self.user_keyboard().await;
                    tg.send_message(&st, Some(&kb), None, None).await;
                }
            }
            "like" | "dislike" => {
                let is_like = prefix == "like";
                let bid: i64 = arg.parse().unwrap_or(0);
                let Some(u) = user.as_deref() else {
                    tg.answer_callback_query(Some("❌ رسانه یافت نشد."), true, None)
                        .await;
                    return;
                };
                // SECURITY: Strictly restrict Master reactions to active Master bundles (`bot_id IS NULL`)
                let valid_master_bundle = if bid > 0 {
                    self.repo
                        .find_bundle_by_id(bid)
                        .await
                        .ok()
                        .flatten()
                        .is_some_and(|b| b.bot_id.is_none() && b.is_active)
                } else {
                    false
                };
                if !valid_master_bundle {
                    tg.answer_callback_query(Some("❌ رسانه یافت نشد."), true, None)
                        .await;
                    return;
                }
                match self.repo.react_to_bundle(bid, u.id, is_like).await {
                    Ok(Some((likes, dislikes))) => {
                        tg.answer_callback_query(
                            Some(if is_like {
                                "👍 ممنون از بازخورد شما!"
                            } else {
                                "🙏 نظر شما ثبت شد."
                            }),
                            false,
                            None,
                        )
                        .await;
                        if let Some(mid) = up.message_id {
                            let kb = Keyboards::like_inline(bid, likes, dislikes);
                            tg.edit_reply_markup(mid, Some(&kb), None).await;
                        }
                    }
                    Ok(None) => {
                        tg.answer_callback_query(
                            Some("شما قبلاً به این رسانه واکنش داده‌اید 😊"),
                            true,
                            None,
                        )
                        .await;
                    }
                    Err(_) => {
                        tg.answer_callback_query(Some("❌ خطا در ثبت واکنش."), true, None)
                            .await;
                    }
                }
            }
            "flowdl" => {
                if arg.is_empty() {
                    tg.answer_callback_query(Some("❌ کد فایل نامعتبر است."), true, None)
                        .await;
                    return;
                }
                tg.answer_callback_query(None, false, None).await;
                self.deliver_via_telegram(
                    tg,
                    user,
                    up.chat_id,
                    arg,
                    &up.first_name,
                    up.callback_id.as_deref(),
                )
                .await;
            }
            "flow" => {
                let flows = self.repo.active_flows_cached().await.unwrap_or_default();
                let clean = arg.trim_start_matches('/');
                let found = if let Ok(fid) = arg.parse::<i64>() {
                    flows.into_iter().find(|f| f.id == fid)
                } else {
                    flows
                        .into_iter()
                        .find(|f| f.trigger_value == arg || f.trigger_value == clean)
                };
                let Some(flow) = found else {
                    tg.answer_callback_query(Some("❌ این بخش غیرفعال شده است."), true, None)
                        .await;
                    return;
                };
                tg.answer_callback_query(None, false, None).await;
                self.execute_flow(tg, user, up, &flow).await;
            }
            // Admin ticket reply button emitted by Laravel `TicketService::notifyAdminsNewTicket`
            "reply" => {
                let can_tickets = user
                    .as_deref()
                    .map(|u| u.has_permission("tickets"))
                    .unwrap_or(false);
                if !can_tickets {
                    tg.answer_callback_query(
                        Some("⛔ شما مجوز پاسخ به تیکت‌ها را ندارید."),
                        true,
                        None,
                    )
                    .await;
                    return;
                }
                let target_tg_id: i64 = arg.parse().unwrap_or(0);
                if target_tg_id <= 0 {
                    tg.answer_callback_query(Some("❌ شناسه کاربر نامعتبر است."), true, None)
                        .await;
                    return;
                }
                if let Some(u) = user.as_deref_mut() {
                    u.step = Some("admin_ticket_reply".to_string());
                    u.step_payload = Some(target_tg_id.to_string());
                    if let Err(e) = self
                        .repo
                        .update_user_step(
                            u.id,
                            Some("admin_ticket_reply"),
                            Some(&target_tg_id.to_string()),
                        )
                        .await
                    {
                        log_db_warn("master.reply_cb.step", &e);
                    }
                }
                tg.answer_callback_query(Some("✍️ پاسخ خود را ارسال کنید"), false, None)
                    .await;
                let back = Keyboards::back();
                tg.send_message(
                    &format!(
                        "↪ پاسخ خود برای کاربر <code>{target_tg_id}</code> را تایپ و ارسال کنید:"
                    ),
                    Some(&back),
                    None,
                    None,
                )
                .await;
            }
            // Admin ticket close button emitted by Laravel `TicketService::notifyAdminsNewTicket`
            "tktclose" => {
                let can_tickets = user
                    .as_deref()
                    .map(|u| u.has_permission("tickets"))
                    .unwrap_or(false);
                if !can_tickets {
                    tg.answer_callback_query(
                        Some("⛔ شما مجوز بستن تیکت‌ها را ندارید."),
                        true,
                        None,
                    )
                    .await;
                    return;
                }
                let ticket_id: i64 = arg.parse().unwrap_or(0);
                if ticket_id <= 0 {
                    tg.answer_callback_query(Some("❌ شماره تیکت نامعتبر است."), true, None)
                        .await;
                    return;
                }
                match self.repo.close_support_ticket(ticket_id).await {
                    Ok(Some(owner_tg_id)) => {
                        tg.answer_callback_query(Some("✅ تیکت بسته شد."), false, None)
                            .await;
                        if let Some(mid) = up.message_id {
                            tg.edit_reply_markup(mid, None, None).await;
                        }
                        if owner_tg_id > 0 {
                            tg.send_message(
                                &format!("✅ تیکت #{ticket_id} شما توسط تیم پشتیبانی بسته شد."),
                                None,
                                None,
                                Some(owner_tg_id),
                            )
                            .await;
                        }
                    }
                    Ok(None) => {
                        tg.answer_callback_query(Some("❌ تیکت یافت نشد."), true, None)
                            .await;
                    }
                    Err(e) => {
                        log_db_warn("master.tktclose", &e);
                        tg.answer_callback_query(Some("❌ خطا در بستن تیکت."), true, None)
                            .await;
                    }
                }
            }
            _ => {
                tg.answer_callback_query(None, false, None).await;
            }
        }
    }

    async fn handle_message(
        &self,
        tg: &TelegramApi,
        mut user: Option<&mut User>,
        up: &TelegramUpdate,
    ) {
        if !up.command.is_empty() && !up.is_command_for(self.bot_username(tg)) {
            return;
        }

        // 1. Slash commands
        if !up.command.is_empty() {
            match up.command.as_str() {
                "start" => {
                    let payload =
                        strip_legacy_prefix(&up.command_payload, &self.config.legacy_prefixes);
                    if !payload.is_empty() {
                        if let Some(u) = user.as_deref_mut() {
                            u.step = None;
                            u.step_payload = None;
                            let _ = self.repo.update_user_step(u.id, None, None).await;
                        }
                        self.deliver_via_telegram(
                            tg,
                            user,
                            up.chat_id,
                            payload,
                            &up.first_name,
                            None,
                        )
                        .await;
                        return;
                    }
                    if let Some(u) = user.as_deref_mut() {
                        u.step = None;
                        u.step_payload = None;
                        let _ = self.repo.update_user_step(u.id, None, None).await;
                    }
                    if self.join_ok(tg, user.as_deref(), up.from_id, false).await {
                        let text = self.start_text(tg, user.as_deref(), &up.first_name).await;
                        let kb = self.user_keyboard().await;
                        tg.send_message(&text, Some(&kb), None, None).await;
                        if let Some(inline) = self.welcome_inline_keyboard().await {
                            tg.send_message("👇 دسترسی سریع:", Some(&inline), None, None)
                                .await;
                        }
                    } else {
                        let prompt = self
                            .join_prompt_text(tg, user.as_deref(), &up.first_name)
                            .await;
                        let kb = self.join_keyboard(tg, "join|").await;
                        tg.send_message(&prompt, Some(&kb), None, None).await;
                    }
                    return;
                }
                "dl" | "get" => {
                    let clean_code =
                        strip_legacy_prefix(&up.command_payload, &self.config.legacy_prefixes);
                    if !clean_code.is_empty() {
                        if let Some(u) = user.as_deref_mut() {
                            u.step = None;
                            u.step_payload = None;
                            let _ = self.repo.update_user_step(u.id, None, None).await;
                        }
                        self.deliver_via_telegram(
                            tg,
                            user,
                            up.chat_id,
                            clean_code,
                            &up.first_name,
                            None,
                        )
                        .await;
                        return;
                    }
                }
                "weblogin" => {
                    // Defense-in-depth: OTPs are strictly private-chat only
                    if !up.is_private() {
                        return;
                    }
                    if let Some(u) = user.as_deref() {
                        if let Ok(otp) = self.repo.issue_web_login_otp(u).await {
                            let login_url =
                                format!("{}/login", self.config.site_url.trim_end_matches('/'));
                            tg.send_message(
                                &format!(
                                    "🔐 <b>کد یک‌بارمصرف ورود به پنل وب:</b>\n\n\
                                     <code>{otp}</code>\n\n\
                                     ⏳ مدت اعتبار: <b>۱۰ دقیقه</b>\n\
                                     🌐 آدرس ورود: {}\n\
                                     ⚠️ این کد محرمانه است؛ آن را در اختیار دیگران قرار ندهید.",
                                    escape_html(&login_url)
                                ),
                                None,
                                None,
                                None,
                            )
                            .await;
                        }
                        return;
                    }
                }
                "stats" => {
                    if user
                        .as_deref()
                        .map(|u| u.has_permission("settings") || u.has_permission("users"))
                        .unwrap_or(false)
                    {
                        if let Ok(c) = self.repo.summary_counts().await {
                            tg.send_message(
                                &format!(
                                    "📊 <b>آمار لحظه‌ای ربات (Rust Engine)</b>\n\n\
                                     👥 کل کاربران: <code>{}</code>\n\
                                     📦 بسته‌های فعال: <code>{}</code>\n\
                                     📥 کل دانلودها: <code>{}</code>\n\
                                     🤖 ربات‌های فعال: <code>{}</code>\n\
                                     🎫 تیکت‌های باز: <code>{}</code>",
                                    number_format(c.users),
                                    number_format(c.bundles),
                                    number_format(c.downloads),
                                    number_format(c.active_bots),
                                    number_format(c.open_tickets),
                                ),
                                None,
                                None,
                                None,
                            )
                            .await;
                        }
                        return;
                    }
                }
                "help" => {
                    let is_admin = user.as_deref().map(|u| u.is_admin()).unwrap_or(false);
                    let mut help = "📖 <b>راهنمای استفاده از ربات</b>\n\n\
                        • <code>/start</code> — بازگشت به منوی اصلی\n\
                        • <code>/dl کد</code> یا باز کردن لینک مستقیم — دریافت فایل یا بستهٔ رسانه‌ای\n\
                        • <code>/weblogin</code> — دریافت کد یک‌بارمصرف ورود به پنل وب"
                        .to_string();
                    if is_admin {
                        help.push_str(
                            "\n\n🛡 <b>دستورهای مدیریتی:</b>\n\
                             • <code>/stats</code> — دریافت آمار لحظه‌ای ربات\n\
                             • پنل مدیریت کامل در وب‌سایت (<code>/admin</code>) در دسترس است.",
                        );
                    }
                    let kb = if is_admin {
                        None
                    } else {
                        Some(self.user_keyboard().await)
                    };
                    tg.send_message(&help, kb.as_deref(), None, None).await;
                    return;
                }
                _ => {
                    let flows = self.repo.active_flows_cached().await.unwrap_or_default();
                    if let Some(flow) = flows.into_iter().find(|f| {
                        f.trigger_type == "command" && f.normalized_command() == up.command
                    }) {
                        self.execute_flow(tg, user, up, &flow).await;
                        return;
                    }
                }
            }
        }

        let t = up.text.trim();
        let is_back = t == "🔙" || t == "🔙 بازگشت" || t == "🔄 منوی اصلی";

        // 2. Active user/admin step
        if !is_back {
            let current_step = user.as_deref().and_then(|u| u.step.clone());
            if let Some(step) = current_step {
                if step == "admin_ticket_reply" {
                    let is_allowed = user
                        .as_deref()
                        .map(|u| u.has_permission("tickets"))
                        .unwrap_or(false);
                    let target_tg_id: i64 = user
                        .as_deref()
                        .and_then(|u| u.step_payload.as_deref())
                        .and_then(|s| s.parse().ok())
                        .unwrap_or(0);
                    let admin_id = user.as_deref().map(|u| u.id).unwrap_or(0);
                    if let Some(u) = user.as_deref_mut() {
                        u.step = None;
                        u.step_payload = None;
                        let _ = self.repo.update_user_step(u.id, None, None).await;
                    }
                    if !is_allowed || target_tg_id <= 0 || t.is_empty() {
                        tg.send_message("❌ ارسال پاسخ نامعتبر است.", None, None, None)
                            .await;
                        return;
                    }
                    let safe_body = escape_html(t);
                    let ticket_id = self
                        .repo
                        .record_admin_ticket_reply_by_tg(target_tg_id, admin_id, t, up.message_id)
                        .await
                        .ok()
                        .flatten();
                    let header = match ticket_id {
                        Some(tid) => format!("📩 <b>پاسخ پشتیبانی (تیکت #{tid}):</b>"),
                        None => "📩 <b>پاسخ پشتیبانی:</b>".to_string(),
                    };
                    let res = tg
                        .send_message(
                            &format!("{header}\n\n{safe_body}"),
                            None,
                            None,
                            Some(target_tg_id),
                        )
                        .await;
                    let confirm = if res.ok {
                        "✅ پاسخ شما برای کاربر ارسال و در تاریخچه ثبت شد."
                    } else {
                        "⚠️ پاسخ در سیستم ثبت شد اما ارسال به تلگرام کاربر ناموفق بود (ممکن است ربات را بلاک کرده باشد)."
                    };
                    tg.send_message(confirm, None, None, None).await;
                    return;
                }

                if step == "getfilepass" {
                    let code = user
                        .as_deref()
                        .and_then(|u| u.step_payload.clone())
                        .unwrap_or_default();
                    let found = if code.is_empty() {
                        None
                    } else {
                        self.repo
                            .find_active_bundle_by_code(&code, None)
                            .await
                            .ok()
                            .flatten()
                    };
                    let Some((bundle, items)) = found else {
                        if let Some(u) = user.as_deref_mut() {
                            u.step = None;
                            u.step_payload = None;
                            let _ = self.repo.update_user_step(u.id, None, None).await;
                        }
                        tg.send_message("❌ این رسانه دیگر فعال یا موجود نیست.", None, None, None)
                            .await;
                        return;
                    };
                    if !self.delivery.verify_password(&bundle, t).await {
                        tg.send_message(
                            "❌ رمز عبور اشتباه است. لطفاً دوباره وارد کنید یا روی «🔙 بازگشت» بزنید.",
                            None,
                            None,
                            None,
                        )
                        .await;
                        return;
                    }
                    if let Some(u) = user.as_deref_mut() {
                        u.step = None;
                        u.step_payload = None;
                        let _ = self.repo.update_user_step(u.id, None, None).await;
                    }
                    // Route through post-password checks (max_downloads + join_ok + seen_lock!)
                    self.deliver_post_password(
                        tg,
                        user,
                        up.chat_id,
                        &bundle,
                        &items,
                        &up.first_name,
                        None,
                    )
                    .await;
                    return;
                }

                if step == "contact" {
                    if let Some(u) = user.as_deref_mut() {
                        u.step = None;
                        u.step_payload = None;
                        let _ = self.repo.update_user_step(u.id, None, None).await;
                        if self
                            .repo
                            .setting_is("contact_active")
                            .await
                            .unwrap_or(false)
                        {
                            let body = if t.is_empty() {
                                "📎 پیام رسانه‌ای از تلگرام"
                            } else {
                                t
                            };
                            if let Ok(tid) = self
                                .repo
                                .create_support_ticket(u.id, body, "پشتیبانی تلگرام", up.message_id)
                                .await
                            {
                                tg.send_message(
                                    &format!(
                                        "✅ پیام شما با شماره تیکت #{tid} برای پشتیبانی ارسال شد."
                                    ),
                                    None,
                                    None,
                                    None,
                                )
                                .await;
                                if let Ok(admins) = self
                                    .repo
                                    .admin_telegram_ids(
                                        self.config.owner_id,
                                        &self.config.admin_ids,
                                    )
                                    .await
                                {
                                    let safe_body = escape_html(body);
                                    let kb = Keyboards::inline(vec![vec![
                                        json!({"text": "↪ پاسخ به کاربر", "callback_data": format!("reply|{}", up.from_id)}),
                                        json!({"text": "✅ بستن تیکت", "callback_data": format!("tktclose|{tid}")}),
                                    ]]);
                                    for aid in admins {
                                        tg.send_message(
                                            &format!(
                                                "🎫 <b>تیکت جدید #{tid}</b>\n👤 کاربر: <code>{}</code>\n\n{safe_body}",
                                                up.from_id
                                            ),
                                            Some(&kb),
                                            None,
                                            Some(aid),
                                        )
                                        .await;
                                    }
                                }
                            }
                        }
                    }
                    return;
                }
            }
        }

        // 3. Seen-lock confirmation (re-checks join_ok & max_downloads!)
        if t == "✅ مشاهده کردم" {
            if let Some(u) = user.as_deref_mut() {
                if u.step.as_deref() == Some("seenwait") {
                    let payload = u.step_payload.clone().unwrap_or_default();
                    let mut parts = payload.split('|');
                    let code = parts.next().unwrap_or("");
                    let until: i64 = parts.next().and_then(|s| s.parse().ok()).unwrap_or(0);
                    let now_ts = Utc::now().timestamp();
                    if now_ts < until {
                        let rem = until - now_ts;
                        tg.send_message(
                            &format!("⏳ لطفاً چند لحظه دیگر دکمه را بزنید؛ {rem} ثانیه تا پایان زمان مشاهده باقی مانده است."),
                            None,
                            None,
                            None,
                        )
                        .await;
                        return;
                    }
                    if !self.join_ok(tg, Some(u), up.from_id, false).await {
                        let prompt = self.join_prompt_text(tg, Some(u), &up.first_name).await;
                        let kb = self.join_keyboard(tg, &format!("join|{code}")).await;
                        tg.send_message(&prompt, Some(&kb), None, None).await;
                        return;
                    }
                    if let Ok(Some((bundle, items))) =
                        self.repo.find_active_bundle_by_code(code, None).await
                    {
                        if bundle.is_limit_reached() {
                            u.step = None;
                            u.step_payload = None;
                            let _ = self.repo.update_user_step(u.id, None, None).await;
                            tg.send_message(
                                "😕 متأسفیم! محدودیت دانلود این رسانه به پایان رسیده است.",
                                None,
                                None,
                                None,
                            )
                            .await;
                            return;
                        }
                        self.delivery
                            .send_bundle_to_telegram(
                                tg,
                                &bundle,
                                &items,
                                Some(u),
                                up.chat_id,
                                &up.first_name,
                                None,
                            )
                            .await;
                        return;
                    }
                    // Bundle was deleted/deactivated while waiting — clear stuck `seenwait` step!
                    u.step = None;
                    u.step_payload = None;
                    let _ = self.repo.update_user_step(u.id, None, None).await;
                }
                tg.send_message(
                    "ℹ️ مرحلهٔ قفل مشاهده فعالی برای شما ثبت نشده است؛ لطفاً دوباره لینک رسانه را باز کنید.",
                    None,
                    None,
                    None,
                )
                .await;
                return;
            }
        }

        // 4. Back / Home
        if is_back {
            if let Some(u) = user.as_deref_mut() {
                u.step = None;
                u.step_payload = None;
                let _ = self.repo.update_user_step(u.id, None, None).await;
            }
            let st = self.start_text(tg, user.as_deref(), &up.first_name).await;
            let kb = self.user_keyboard().await;
            tg.send_message(&st, Some(&kb), None, None).await;
            return;
        }

        // 5. Built-in buttons: Site, Top downloads, Contact
        let site_label = self
            .label_setting("btn_site_label", "🌐 ورود به وب‌سایت")
            .await;
        if self
            .repo
            .setting_is("show_site_button")
            .await
            .unwrap_or(false)
            && t == site_label
        {
            let files_url = format!("{}/files", self.config.site_url.trim_end_matches('/'));
            let kb = Keyboards::inline(vec![vec![
                json!({"text": "🌐 باز کردن وب‌سایت", "url": files_url}),
            ]]);
            tg.send_message(
                "🌐 برای مشاهدهٔ آرشیو فایل‌ها و ورود سریع، دکمهٔ زیر را لمس کنید:\n💡 برای دریافت کد ورود فوری، دستور <code>/weblogin</code> را ارسال کنید.",
                Some(&kb),
                None,
                None,
            )
            .await;
            return;
        }

        let top_label = self
            .label_setting("btn_top_label", "🌟 بیشترین دانلودی ها 🌟")
            .await;
        if t == "🌟 بیشترین دانلودی ها 🌟" || t == top_label {
            if !self.repo.setting_is("top_active").await.unwrap_or(false) {
                return;
            }
            let limit = self
                .repo
                .setting_int("top_limit", 20)
                .await
                .unwrap_or(20)
                .max(1);
            let bundles = self.repo.top_bundles(limit).await.unwrap_or_default();
            if bundles.is_empty() {
                tg.send_message("❌ هنوز رسانه‌ای در ربات منتشر نشده است.", None, None, None)
                    .await;
                return;
            }
            let bot_username = self.bot_username(tg);
            let mut out = String::from("🏆 <b>فهرست پردانلودترین رسانه‌ها</b>\n\n");
            for (i, b) in bundles.iter().enumerate() {
                let title = escape_html(&b.display_title());
                let link = escape_html(&format!("https://t.me/{bot_username}?start=dl_{}", b.code));
                out.push_str(&format!(
                    "{}. <b>{title}</b>\n🔗 {link}\n📥 {} دانلود\n━━━━━━━━━━\n",
                    i + 1,
                    number_format(b.downloads_count)
                ));
            }
            tg.send_message(&out, None, None, None).await;
            return;
        }

        let contact_label = self
            .label_setting("btn_contact_label", "💬 ارتباط با ما")
            .await;
        if t == "💬 ارتباط با ما" || t == contact_label {
            if self
                .repo
                .setting_is("contact_active")
                .await
                .unwrap_or(false)
            {
                if let Some(u) = user.as_deref_mut() {
                    u.step = Some("contact".to_string());
                    u.step_payload = None;
                    let _ = self
                        .repo
                        .update_user_step(u.id, Some("contact"), None)
                        .await;
                }
                let back = Keyboards::back();
                tg.send_message(
                    "💬 لطفاً پیام خود را بنویسید تا برای تیم پشتیبانی ارسال شود.",
                    Some(&back),
                    None,
                    None,
                )
                .await;
            }
            return;
        }

        // 6. Custom BotFlows (button exact match, then keyword)
        if !t.is_empty() {
            let flows = self.repo.active_flows_cached().await.unwrap_or_default();
            let matched = flows
                .iter()
                .find(|f| f.trigger_type == "button" && f.trigger_value == t)
                .or_else(|| {
                    flows.iter().find(|f| {
                        f.trigger_type == "keyword"
                            && !f.trigger_value.is_empty()
                            && case_insensitive_contains(t, &f.trigger_value)
                    })
                })
                .cloned();
            if let Some(flow) = matched {
                self.execute_flow(tg, user, up, &flow).await;
                return;
            }

            let is_admin = user.as_deref().map(|u| u.is_admin()).unwrap_or(false);
            let has_step = user.as_deref().and_then(|u| u.step.as_deref()).is_some();
            let fallback = self
                .repo
                .setting_raw("fallback_text", "")
                .await
                .unwrap_or_default();
            if !fallback.trim().is_empty() && !is_admin && !has_step {
                let text = self
                    .fill_text(tg, fallback.trim(), user.as_deref(), &up.first_name)
                    .await;
                let kb = self.user_keyboard().await;
                tg.send_message(&text, Some(&kb), None, None).await;
            }
        }
    }

    async fn deliver_via_telegram(
        &self,
        tg: &TelegramApi,
        mut user: Option<&mut User>,
        chat_id: i64,
        code: &str,
        first_name: &str,
        callback_id: Option<&str>,
    ) {
        let found = self
            .repo
            .find_active_bundle_by_code(code, None)
            .await
            .ok()
            .flatten();
        let Some((bundle, items)) = found else {
            tg.send_message(
                "❌ کاربر گرامی، این رسانه در ربات موجود نیست یا غیرفعال شده است.",
                None,
                None,
                Some(chat_id),
            )
            .await;
            return;
        };
        if items.is_empty() {
            tg.send_message(
                "❌ کاربر گرامی، این رسانه در ربات موجود نیست یا غیرفعال شده است.",
                None,
                None,
                Some(chat_id),
            )
            .await;
            return;
        }
        if bundle.is_limit_reached() {
            tg.send_message(
                "😕 متأسفیم! محدودیت دانلود این رسانه به پایان رسیده است.",
                None,
                None,
                Some(chat_id),
            )
            .await;
            return;
        }
        // Check force-join BEFORE password prompt so unjoined users don't enter the password twice
        let user_tg_id = user
            .as_deref()
            .and_then(|u| u.telegram_id)
            .unwrap_or(chat_id);
        if !self.join_ok(tg, user.as_deref(), user_tg_id, false).await {
            let prompt = self.join_prompt_text(tg, user.as_deref(), first_name).await;
            let kb = self
                .join_keyboard(tg, &format!("join|{}", bundle.code))
                .await;
            tg.send_message(&prompt, Some(&kb), None, Some(chat_id))
                .await;
            return;
        }
        if bundle.has_password() {
            if let Some(u) = user.as_deref_mut() {
                u.step = Some("getfilepass".to_string());
                u.step_payload = Some(bundle.code.clone());
                let _ = self
                    .repo
                    .update_user_step(u.id, Some("getfilepass"), Some(&bundle.code))
                    .await;
                let back = Keyboards::back();
                tg.send_message(
                    "🔑 لطفاً رمز عبور این رسانه را وارد کنید:",
                    Some(&back),
                    None,
                    Some(chat_id),
                )
                .await;
                return;
            }
        }
        self.deliver_post_password(tg, user, chat_id, &bundle, &items, first_name, callback_id)
            .await;
    }

    #[allow(clippy::too_many_arguments)]
    async fn deliver_post_password(
        &self,
        tg: &TelegramApi,
        mut user: Option<&mut User>,
        chat_id: i64,
        bundle: &MediaBundle,
        items: &[MediaItem],
        first_name: &str,
        callback_id: Option<&str>,
    ) {
        if bundle.is_limit_reached() {
            tg.send_message(
                "😕 متأسفیم! محدودیت دانلود این رسانه به پایان رسیده است.",
                None,
                None,
                Some(chat_id),
            )
            .await;
            return;
        }
        let user_tg_id = user
            .as_deref()
            .and_then(|u| u.telegram_id)
            .unwrap_or(chat_id);
        if !self.join_ok(tg, user.as_deref(), user_tg_id, false).await {
            let prompt = self.join_prompt_text(tg, user.as_deref(), first_name).await;
            let kb = self
                .join_keyboard(tg, &format!("join|{}", bundle.code))
                .await;
            tg.send_message(&prompt, Some(&kb), None, Some(chat_id))
                .await;
            return;
        }

        // Seen lock check (enforced even after password verification!)
        let is_admin = user.as_deref().map(|u| u.is_admin()).unwrap_or(false);
        if !is_admin && self.repo.setting_is("seen_active").await.unwrap_or(false) {
            if let Ok(Some(seen_ch)) = self.repo.active_seen_lock().await {
                if let Some(u) = user.as_deref_mut() {
                    let (state, rem) = if u.step.as_deref() == Some("seenwait") {
                        let payload = u.step_payload.as_deref().unwrap_or("");
                        let mut parts = payload.split('|');
                        let step_code = parts.next().unwrap_or("");
                        let until: i64 = parts.next().and_then(|s| s.parse().ok()).unwrap_or(0);
                        if step_code == bundle.code {
                            let now_ts = Utc::now().timestamp();
                            if now_ts >= until {
                                ("done", 0)
                            } else {
                                ("waiting", until - now_ts)
                            }
                        } else {
                            ("none", 0)
                        }
                    } else {
                        ("none", 0)
                    };

                    if state == "none" {
                        let wait_sec = self
                            .repo
                            .setting_int("seen_time", 60)
                            .await
                            .unwrap_or(60)
                            .max(10);
                        let until = Utc::now().timestamp() + wait_sec;
                        let payload_str = format!("{}|{until}", bundle.code);
                        u.step = Some("seenwait".to_string());
                        u.step_payload = Some(payload_str.clone());
                        let _ = self
                            .repo
                            .update_user_step(u.id, Some("seenwait"), Some(&payload_str))
                            .await;

                        let mut url = seen_ch.public_url();
                        if url.is_none() && seen_ch.is_numeric_id() {
                            if let Some(chat) = tg.get_chat(&seen_ch.normalized_telegram_id()).await
                            {
                                if let Some(inv) = chat
                                    .get("invite_link")
                                    .and_then(Value::as_str)
                                    .filter(|s| !s.is_empty())
                                {
                                    let _ = self
                                        .repo
                                        .update_lock_invite_link(seen_ch.id, None, inv)
                                        .await;
                                    url = Some(inv.to_string());
                                }
                            }
                        }

                        let kb = Keyboards::reply(vec![
                            vec![json!({"text": "✅ مشاهده کردم"})],
                            vec![json!({"text": "🔙 بازگشت"})],
                        ]);
                        if let Some(u_link) = url {
                            let ikb = Keyboards::inline(vec![vec![
                                json!({"text": "👁 ورود به کانال و مشاهده پست", "url": u_link}),
                            ]]);
                            tg.send_message(
                                &format!("👁 لطفاً وارد کانال شوید و پست‌های اخیر را حداقل به مدت <b>{wait_sec} ثانیه</b> مشاهده کنید؛ سپس دکمه «✅ مشاهده کردم» را بزنید."),
                                Some(&ikb),
                                None,
                                Some(chat_id),
                            ).await;
                            tg.send_message(
                                "👇 پس از گذشت زمان تعیین‌شده، دکمه زیر را لمس کنید:",
                                Some(&kb),
                                None,
                                Some(chat_id),
                            )
                            .await;
                        } else {
                            tg.send_message(
                                &format!("👁 لطفاً وارد کانال شوید و پست‌های اخیر را حداقل به مدت <b>{wait_sec} ثانیه</b> مشاهده کنید؛ سپس دکمه «✅ مشاهده کردم» را بزنید."),
                                Some(&kb),
                                None,
                                Some(chat_id),
                            ).await;
                        }
                        return;
                    } else if state == "waiting" {
                        let wait_msg = format!("⏳ لطفاً مطالب را با آرامش مشاهده کنید و تا پایان زمان ({rem} ثانیه باقی‌مانده) صبر کنید.");
                        if let Some(cid) = callback_id {
                            tg.answer_callback_query(Some(&wait_msg), true, Some(cid))
                                .await;
                        } else {
                            tg.send_message(&wait_msg, None, None, Some(chat_id)).await;
                        }
                        return;
                    }
                }
            }
        }

        self.delivery
            .send_bundle_to_telegram(tg, bundle, items, user, chat_id, first_name, None)
            .await;
    }

    async fn execute_flow(
        &self,
        tg: &TelegramApi,
        user: Option<&mut User>,
        up: &TelegramUpdate,
        flow: &BotFlow,
    ) {
        if let Some(u) = user {
            u.step = None;
            u.step_payload = None;
            let _ = self.repo.update_user_step(u.id, None, None).await;
            let text = self
                .fill_text(tg, &flow.response_text, Some(u), &up.first_name)
                .await;
            let inline = flow
                .inline_buttons
                .as_ref()
                .and_then(|v| self.compile_inline_buttons(v));
            tg.send_message(&text, inline.as_deref(), None, None).await;
        } else {
            let text = self
                .fill_text(tg, &flow.response_text, None, &up.first_name)
                .await;
            let inline = flow
                .inline_buttons
                .as_ref()
                .and_then(|v| self.compile_inline_buttons(v));
            tg.send_message(&text, inline.as_deref(), None, None).await;
        }
    }

    async fn join_ok(
        &self,
        tg: &TelegramApi,
        user: Option<&User>,
        uid: i64,
        bypass_cache: bool,
    ) -> bool {
        if user.map(|u| u.is_admin()).unwrap_or(false) {
            return true;
        }
        if uid <= 0 {
            return false;
        }
        let locks = match self.repo.active_join_locks_cached(None).await {
            Ok(l) => l,
            Err(e) => {
                log_db_warn("master.join_ok.locks", &e);
                return false; // Fail-closed on DB error
            }
        };
        for lock in &locks {
            if !tg
                .is_member_joined_cached(
                    &lock.normalized_telegram_id(),
                    uid,
                    bypass_cache,
                    "master",
                )
                .await
            {
                return false;
            }
        }
        true
    }

    async fn join_prompt_text(
        &self,
        tg: &TelegramApi,
        user: Option<&User>,
        first_name: &str,
    ) -> String {
        let custom = self
            .repo
            .setting_raw("join_text", "")
            .await
            .unwrap_or_default();
        if custom.is_empty() || custom == self.config.default_join_text {
            return self.config.default_join_text.clone();
        }
        let first_ch = self
            .repo
            .active_join_locks_cached(None)
            .await
            .ok()
            .and_then(|v| v.first().map(|l| escape_html(&l.channel_identifier)))
            .unwrap_or_default();
        self.fill_text(tg, &custom, user, first_name)
            .await
            .replace("{CHANNEL}", &first_ch)
    }

    async fn join_keyboard(&self, tg: &TelegramApi, callback_data: &str) -> String {
        let locks = self
            .repo
            .active_join_locks_cached(None)
            .await
            .unwrap_or_default();
        let order = [
            "اول",
            "دوم",
            "سوم",
            "چهارم",
            "پنجم",
            "ششم",
            "هفتم",
            "هشتم",
            "نهم",
        ];
        let mut rows: Vec<Vec<Value>> = Vec::new();
        let mut i = 1usize;

        for lock in &locks {
            let mut url = lock.public_url();
            if url.is_none() && lock.is_numeric_id() {
                if let Some(chat) = tg.get_chat(&lock.normalized_telegram_id()).await {
                    if let Some(inv) = chat.get("invite_link").and_then(Value::as_str) {
                        if !inv.is_empty() {
                            let _ = self.repo.update_lock_invite_link(lock.id, None, inv).await;
                            url = Some(inv.to_string());
                        }
                    }
                }
            }
            let Some(u) = url else { continue };
            if lock.kind == "temp" {
                if let Some(exp) = lock.expires_at {
                    let rem_mins = ((exp - Utc::now()).num_seconds().max(60) + 59) / 60;
                    rows.push(vec![
                        json!({"text": format!("⏱ عضویت موقت ({rem_mins} دقیقه)"), "url": u}),
                    ]);
                    continue;
                }
            }
            let label = order.get(i - 1).copied().unwrap_or("");
            let lbl = if label.is_empty() {
                i.to_string()
            } else {
                label.to_string()
            };
            rows.push(vec![
                json!({"text": format!("📢 عضویت در کانال {lbl}"), "url": u}),
            ]);
            i += 1;
        }
        rows.push(vec![
            json!({"text": "✅ عضو شدم، بررسی کن", "callback_data": callback_data}),
        ]);
        Keyboards::inline(rows)
    }

    async fn label_setting(&self, key: &str, default: &str) -> String {
        let val = self
            .repo
            .setting_raw(key, default)
            .await
            .unwrap_or_default();
        if val.trim().is_empty() {
            default.to_string()
        } else {
            val.trim().to_string()
        }
    }

    async fn user_keyboard(&self) -> String {
        let flows = self.repo.active_flows_cached().await.unwrap_or_default();
        let custom_buttons: Vec<String> = flows
            .into_iter()
            .filter(|f| f.trigger_type == "button" && f.show_in_main_menu)
            .map(|f| f.trigger_value)
            .collect();
        let show_site = self
            .repo
            .setting_is("show_site_button")
            .await
            .unwrap_or(false);
        let site_url = if show_site {
            Some(format!(
                "{}/files",
                self.config.site_url.trim_end_matches('/')
            ))
        } else {
            None
        };
        let top_label = self
            .label_setting("btn_top_label", "🌟 بیشترین دانلودی ها 🌟")
            .await;
        let contact_label = self
            .label_setting("btn_contact_label", "💬 ارتباط با ما")
            .await;
        let site_label = self
            .label_setting("btn_site_label", "🌐 ورود به وب‌سایت")
            .await;

        Keyboards::user_keyboard(
            self.repo.setting_is("top_active").await.unwrap_or(false),
            self.repo
                .setting_is("contact_active")
                .await
                .unwrap_or(false),
            &custom_buttons,
            &top_label,
            &contact_label,
            site_url.as_deref(),
            &site_label,
        )
    }

    async fn welcome_inline_keyboard(&self) -> Option<String> {
        let raw = self
            .repo
            .setting_raw("welcome_inline_buttons", "[]")
            .await
            .ok()?;
        let val: Value = serde_json::from_str(&raw).ok()?;
        self.compile_inline_buttons(&val)
    }

    fn compile_inline_buttons(&self, config: &Value) -> Option<String> {
        let arr = config.as_array()?;
        if arr.is_empty() {
            return None;
        }
        let is_flat = arr[0]
            .as_object()
            .map(|o| o.contains_key("text"))
            .unwrap_or(false);
        let mut rows: Vec<Vec<Value>> = Vec::new();

        if is_flat {
            let mut grouped: BTreeMap<usize, Vec<Value>> = BTreeMap::new();
            for (idx, btn) in arr.iter().enumerate() {
                if let Some(built) = self.normalize_inline_btn(btn) {
                    let r = btn
                        .get("row")
                        .and_then(Value::as_u64)
                        .map(|v| v as usize)
                        .unwrap_or(idx);
                    grouped.entry(r).or_default().push(built);
                }
            }
            rows = grouped.into_values().collect();
        } else {
            for row in arr {
                if let Some(btns) = row.as_array() {
                    let compiled: Vec<Value> = btns
                        .iter()
                        .filter_map(|b| self.normalize_inline_btn(b))
                        .collect();
                    if !compiled.is_empty() {
                        rows.push(compiled);
                    }
                }
            }
        }

        if rows.is_empty() {
            None
        } else {
            Some(Keyboards::inline(rows))
        }
    }

    fn normalize_inline_btn(&self, btn: &Value) -> Option<Value> {
        let text = btn.get("text")?.as_str()?.trim();
        if text.is_empty() {
            return None;
        }
        let btype = btn.get("type").and_then(Value::as_str).unwrap_or_else(|| {
            if btn.get("url").is_some() {
                "url"
            } else {
                "callback"
            }
        });
        let value = btn
            .get("value")
            .or_else(|| btn.get("url"))
            .or_else(|| btn.get("callback_data"))
            .and_then(Value::as_str)
            .unwrap_or("")
            .trim();

        match btype {
            "url" => {
                let low = value.to_ascii_lowercase();
                if low.starts_with("http://")
                    || low.starts_with("https://")
                    || low.starts_with("tg://")
                {
                    Some(json!({"text": text, "url": value}))
                } else {
                    None
                }
            }
            "site" => {
                let low = value.to_ascii_lowercase();
                let u = if low.starts_with("http://") || low.starts_with("https://") {
                    value.to_string()
                } else {
                    format!("{}/files", self.config.site_url.trim_end_matches('/'))
                };
                Some(json!({"text": text, "url": u}))
            }
            "bundle" if !value.is_empty() => {
                Some(json!({"text": text, "callback_data": format!("flowdl|{value}")}))
            }
            "flow" if !value.is_empty() => {
                Some(json!({"text": text, "callback_data": format!("flow|{value}")}))
            }
            _ if !value.is_empty() => Some(json!({"text": text, "callback_data": value})),
            _ => None,
        }
    }

    async fn start_text(&self, tg: &TelegramApi, user: Option<&User>, first_name: &str) -> String {
        let tpl = self
            .repo
            .setting_raw("start_text", &self.config.default_start_text)
            .await
            .unwrap_or_else(|_| self.config.default_start_text.clone());
        self.fill_text(tg, &tpl, user, first_name).await
    }

    fn bot_username<'a>(&'a self, tg: &'a TelegramApi) -> &'a str {
        if !self.config.master_username.is_empty() {
            &self.config.master_username
        } else {
            tg.configured_username()
        }
    }

    /// Single-pass placeholder substitution (prevents second-order injection from `{NAME}`).
    async fn fill_text(
        &self,
        tg: &TelegramApi,
        tpl: &str,
        user: Option<&User>,
        first_name: &str,
    ) -> String {
        static TOKEN_RE: OnceLock<Regex> = OnceLock::new();
        let token_re = TOKEN_RE.get_or_init(|| Regex::new(r"\{([A-Z_]{2,32})\}").unwrap());

        let now = Utc::now();
        let raw_name = if !first_name.is_empty() {
            first_name
        } else {
            user.map(|u| u.name.as_str()).unwrap_or("کاربر")
        };
        let site = self.config.site_url.trim_end_matches('/');
        let need_counts = tpl.contains("{BUNDLE_COUNT}") || tpl.contains("{USER_COUNT}");
        let counts = if need_counts {
            self.repo.summary_counts().await.ok()
        } else {
            None
        };

        let safe_name = escape_html(raw_name);
        let date_str = today_tehran(now);
        let time_str = now_time_tehran(now);
        let safe_bot_user = escape_html(self.bot_username(tg));
        let id_str = user
            .and_then(|u| u.telegram_id)
            .map(|id| id.to_string())
            .unwrap_or_default();
        let safe_site = escape_html(site);
        let safe_catalog = escape_html(&format!("{site}/files"));

        token_re
            .replace_all(tpl, |caps: &Captures| -> String {
                match &caps[1] {
                    "NAME" => safe_name.clone(),
                    "DATE" => date_str.clone(),
                    "TIME" => time_str.clone(),
                    "BOTUSER" => safe_bot_user.clone(),
                    "ID" => id_str.clone(),
                    "SITE_URL" => safe_site.clone(),
                    "CATALOG_URL" => safe_catalog.clone(),
                    "BUNDLE_COUNT" => counts
                        .as_ref()
                        .map(|c| c.bundles.to_string())
                        .unwrap_or_default(),
                    "USER_COUNT" => counts
                        .as_ref()
                        .map(|c| c.users.to_string())
                        .unwrap_or_default(),
                    _ => caps[0].to_string(),
                }
            })
            .into_owned()
    }
}
