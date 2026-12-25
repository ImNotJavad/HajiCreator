use chrono::{Duration, Utc};
use haji_domain::jalali::eid_countdown;
use haji_domain::models::{pick_weighted_prize, BotMember, BotNode, ManagedBot};
use haji_domain::telegram::{Keyboards, TelegramUpdate};
use haji_domain::text::{escape_html, number_format};
use haji_domain::visual::render_bar_chart_png;
use haji_infra::db::pool::log_db_warn;
use haji_infra::telegram::TelegramApi;
use serde_json::{json, Value};

use super::menu::{build_inline_children_keyboard, build_reply_keyboard};
use super::template::{fill_child_text, format_leaderboard};
use super::ChildBotEngine;

fn is_safe_url(u: &str) -> bool {
    let low = u.trim().to_ascii_lowercase();
    low.starts_with("https://") || low.starts_with("http://") || low.starts_with("tg://")
}

pub(crate) fn normalize_channel_id(raw: &str) -> String {
    let s = raw.trim();
    if s.starts_with('@')
        || s.starts_with("-100")
        || (s.starts_with('-') && s[1..].chars().all(|c| c.is_ascii_digit()) && s.len() > 1)
    {
        s.to_string()
    } else if !s.is_empty() && s.chars().all(|c| c.is_ascii_digit()) {
        format!("-100{s}")
    } else {
        format!("@{s}")
    }
}

impl ChildBotEngine {
    #[allow(clippy::too_many_arguments)]
    pub(crate) async fn send_menu(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &mut BotMember,
        up: &TelegramUpdate,
        menu_id: Option<i64>,
        edit_inline: bool,
        header_node: Option<&BotNode>,
    ) {
        member.current_menu_id = menu_id;
        if let Err(e) = self
            .repo
            .update_member_menu(
                member.id,
                menu_id,
                member.step.as_deref(),
                member.step_payload.as_deref(),
            )
            .await
        {
            log_db_warn("child.send_menu.update", &e);
        }

        let default_welcome = "سلام {NAME} عزیز!\nبه {BOTNAME} خوش آمدید.";
        let tpl = header_node
            .and_then(|n| n.response_text.as_deref())
            .filter(|s| !s.is_empty())
            .or_else(|| bot.welcome_text.as_deref().filter(|s| !s.is_empty()))
            .unwrap_or(default_welcome);

        let text = fill_child_text(&self.repo, &self.config.site_url, bot, member, up, tpl).await;
        let nodes = self
            .repo
            .active_nodes_cached(bot.id)
            .await
            .unwrap_or_default();
        let reply_kb = build_reply_keyboard(&nodes, menu_id);
        let inline_kb =
            build_inline_children_keyboard(&nodes, menu_id, header_node.and_then(|n| n.parent_id));

        if edit_inline {
            if let (Some(ikb), Some(mid)) = (inline_kb.as_deref(), up.message_id) {
                tg.edit_message_text(mid, &text, Some(ikb), None).await;
                return;
            }
        }

        tg.send_message(&text, Some(&reply_kb), None, None).await;
        if let Some(ikb) = inline_kb {
            tg.send_message("👇 گزینه‌های شیشه‌ای:", Some(&ikb), None, None)
                .await;
        }
    }

    pub(crate) async fn send_coins_card(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &BotMember,
    ) {
        let clean_user = bot.username.trim_start_matches('@');
        let ref_link = escape_html(&format!(
            "https://t.me/{clean_user}?start=ref_{}",
            member.user_telegram_id
        ));
        let reward = bot.setting_i64("coin_referral", 10);
        let safe_bot_name = escape_html(&bot.name);
        let text = format!(
            "💰 <b>کیف پول سکه در {safe_bot_name}</b>\n\n\
             🪙 موجودی فعلی: <code>{}</code> سکه\n\
             👥 زیرمجموعه‌ها: <code>{}</code> نفر\n\
             🎁 پاداش هر دعوت: <code>{}</code> سکه\n\n\
             🔗 لینک دعوت اختصاصی شما:\n<code>{ref_link}</code>",
            number_format(member.coins),
            number_format(member.referrals_count),
            number_format(reward),
        );
        let kb = if bot.setting_bool("wheel_enabled", true) {
            Some(Keyboards::inline(vec![vec![json!({
                "text": "🔄 چرخاندن گردونه شانس",
                "callback_data": "cwheel",
            })]]))
        } else {
            None
        };
        tg.send_message(&text, kb.as_deref(), None, None).await;
    }

    pub(crate) async fn spin_member_wheel(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &mut BotMember,
    ) {
        self.spin_member_wheel_with_quota(tg, bot, member, None)
            .await;
    }

    /// Spins the member wheel; when invoked via a `wheel` node with `max_clicks`, atomically
    /// checks `wheel_enabled`, debits `wheel_cost`, and claims `max_clicks` in one transaction so
    /// disabled wheel / 0-coin users can never burn click quota.
    pub(crate) async fn spin_member_wheel_with_quota(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &mut BotMember,
        quota_node: Option<(&BotNode, &str)>,
    ) {
        if !bot.setting_bool("wheel_enabled", true) {
            tg.send_message(
                "⏸ گردونهٔ شانس در حال حاضر توسط مدیر ربات غیرفعال شده است.",
                None,
                None,
                None,
            )
            .await;
            return;
        }

        let cost = bot.setting_i64("wheel_cost", 15).max(1);
        let after_debit = if let Some((node, safe_title)) = quota_node {
            match self
                .repo
                .debit_and_claim_node_click(member.id, cost, node.id, true)
                .await
            {
                Ok(Ok(Some(bal))) => bal,
                Ok(Ok(None)) => member.coins,
                Ok(Err("coins")) => {
                    tg.send_message(
                        &format!(
                            "❌ برای چرخاندن گردونهٔ شانس حداقل {} سکه نیاز دارید (موجودی فعلی: {}).",
                            number_format(cost),
                            number_format(member.coins)
                        ),
                        None,
                        None,
                        None,
                    )
                    .await;
                    return;
                }
                Ok(Err("quota")) => {
                    tg.send_message(
                        &format!("🚫 ظرفیت استفاده از بخش «{safe_title}» تکمیل شده است."),
                        None,
                        None,
                        None,
                    )
                    .await;
                    return;
                }
                Ok(Err(_)) | Err(_) => {
                    tg.send_message(
                        "❌ خطای موقت در پردازش درخواست. لطفاً دوباره تلاش کنید.",
                        None,
                        None,
                        None,
                    )
                    .await;
                    return;
                }
            }
        } else {
            let Some(bal) = self
                .repo
                .atomic_debit_member_coins(member.id, cost)
                .await
                .unwrap_or(None)
            else {
                tg.send_message(
                    &format!(
                        "❌ برای چرخاندن گردونهٔ شانس حداقل {} سکه نیاز دارید (موجودی فعلی: {}).",
                        number_format(cost),
                        number_format(member.coins)
                    ),
                    None,
                    None,
                    None,
                )
                .await;
                return;
            };
            bal
        };

        let prize = {
            let mut rng = rand::thread_rng();
            pick_weighted_prize(&mut rng)
        };
        let final_balance = if prize.reward > 0 {
            self.repo
                .add_member_coins(member.id, prize.reward)
                .await
                .unwrap_or(after_debit + prize.reward)
        } else {
            after_debit
        };
        member.coins = final_balance;

        let safe_prize = escape_html(prize.label);
        tg.send_message(
            &format!(
                "🎯 نتیجهٔ گردونهٔ شانس: <b>{safe_prize}</b>\n🪙 موجودی جدید: <code>{}</code> سکه",
                number_format(final_balance)
            ),
            None,
            None,
            None,
        )
        .await;
    }

    /// Deliver a child-bot bundle with STRICT `bot_id` isolation, `max_downloads` check, and password verification!
    pub(crate) async fn deliver_child_bundle(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &mut BotMember,
        up: &TelegramUpdate,
        code: &str,
    ) {
        let found = self
            .repo
            .find_active_bundle_by_code(code, Some(bot.id))
            .await
            .unwrap_or(None);
        let Some((bundle, items)) = found else {
            tg.send_message(
                "❌ فایل درخواستی یافت نشد یا غیرفعال شده است.",
                None,
                None,
                None,
            )
            .await;
            return;
        };
        if items.is_empty() {
            tg.send_message(
                "❌ فایل درخواستی یافت نشد یا غیرفعال شده است.",
                None,
                None,
                None,
            )
            .await;
            return;
        }
        if bundle.is_limit_reached() {
            tg.send_message(
                "😕 متأسفیم! محدودیت دانلود این رسانه به پایان رسیده است.",
                None,
                None,
                None,
            )
            .await;
            return;
        }
        if bundle.has_password() {
            member.step = Some("child_bundle_pass".to_string());
            member.step_payload = Some(bundle.code.clone());
            if let Err(e) = self
                .repo
                .update_member_step(member.id, Some("child_bundle_pass"), Some(&bundle.code))
                .await
            {
                log_db_warn("child.deliver_bundle.set_pass_step", &e);
            }
            let kb = Keyboards::reply(vec![
                vec![json!({"text": "↪ بازگشت به منوی قبل"})],
                vec![json!({"text": "🏠 منوی اصلی"})],
            ]);
            tg.send_message(
                "🔑 لطفاً رمز عبور این بسته را وارد کنید:",
                Some(&kb),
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
                None,
                up.chat_id,
                &member.name,
                Some(bot.id),
            )
            .await;
    }

    #[allow(clippy::too_many_arguments)]
    pub(crate) async fn execute_node(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &mut BotMember,
        up: &TelegramUpdate,
        node: &BotNode,
        from_inline: bool,
        skip_code_lock: bool,
    ) {
        let safe_title = escape_html(&node.title);

        if let Some(exp) = node.expires_at {
            if exp <= Utc::now() {
                tg.send_message(
                    &format!("⏳ زمان استفاده از بخش «{safe_title}» به پایان رسیده است."),
                    None,
                    None,
                    None,
                )
                .await;
                return;
            }
        }

        // 1. Check required_channel BEFORE lock_code / max_clicks / coin_cost (avoids double-password loop!)
        if let Some(raw_ch) = node
            .required_channel
            .as_deref()
            .map(str::trim)
            .filter(|s| !s.is_empty())
        {
            let norm_ch = normalize_channel_id(raw_ch);
            let scope = format!("node_{}", node.id);
            let joined = tg
                .is_member_joined_cached(&norm_ch, up.from_id, false, &scope)
                .await;
            if !joined {
                let mut rows: Vec<Vec<Value>> = Vec::new();
                if let Some(stripped) = norm_ch.strip_prefix('@') {
                    rows.push(vec![json!({
                        "text": format!("عضویت در {norm_ch}"),
                        "url": format!("https://t.me/{stripped}"),
                    })]);
                } else if let Some(chat) = tg.get_chat(&norm_ch).await {
                    if let Some(inv) = chat
                        .get("invite_link")
                        .and_then(Value::as_str)
                        .filter(|u| is_safe_url(u))
                    {
                        rows.push(vec![json!({
                            "text": "📢 عضویت در کانال",
                            "url": inv,
                        })]);
                    }
                }
                rows.push(vec![json!({
                    "text": "✅ عضو شدم، باز کن",
                    "callback_data": format!("cnode|{}", node.id),
                })]);
                let safe_ch = escape_html(&norm_ch);
                tg.send_message(
                    &format!("🔐 برای دسترسی به «{safe_title}» ابتدا در کانال <code>{safe_ch}</code> عضو شوید:"),
                    Some(&Keyboards::inline(rows)),
                    None,
                    None,
                )
                .await;
                return;
            }
        }

        if !skip_code_lock {
            if let Some(code) = node.lock_code.as_deref().filter(|s| !s.is_empty()) {
                let _ = code;
                member.step = Some("child_node_code".to_string());
                member.step_payload = Some(node.id.to_string());
                if let Err(e) = self
                    .repo
                    .update_member_step(
                        member.id,
                        Some("child_node_code"),
                        Some(&node.id.to_string()),
                    )
                    .await
                {
                    log_db_warn("child.node.set_code_step", &e);
                }
                let kb = Keyboards::reply(vec![
                    vec![json!({"text": "↪ بازگشت به منوی قبل"})],
                    vec![json!({"text": "🏠 منوی اصلی"})],
                ]);
                tg.send_message(
                    &format!(
                        "🔑 برای باز کردن بخش «{safe_title}» لطفاً رمز اختصاصی آن را ارسال کنید:"
                    ),
                    Some(&kb),
                    None,
                    None,
                )
                .await;
                return;
            }
        }

        // 2. For `wheel` nodes, delegate quota + balance + enabled checks atomically to `spin_member_wheel_with_quota`
        // so disabled wheel or 0-coin users can never consume `max_clicks`!
        let has_quota = node.max_clicks.map(|m| m > 0).unwrap_or(false);
        if node.node_type == "wheel" {
            self.spin_member_wheel_with_quota(
                tg,
                bot,
                member,
                if has_quota {
                    Some((node, &safe_title))
                } else {
                    None
                },
            )
            .await;
            return;
        }

        // 3. Atomically charge coin_cost + claim max_clicks in ONE transaction
        let effective_coin_cost = node.coin_cost.max(0);
        if effective_coin_cost > 0 || has_quota {
            match self
                .repo
                .debit_and_claim_node_click(member.id, effective_coin_cost, node.id, has_quota)
                .await
            {
                Ok(Ok(Some(new_bal))) => member.coins = new_bal,
                Ok(Ok(None)) => {}
                Ok(Err("coins")) => {
                    tg.send_message(
                        &format!(
                            "❌ برای باز کردن این بخش به {} سکه نیاز دارید (موجودی شما: {} سکه).",
                            number_format(effective_coin_cost),
                            number_format(member.coins)
                        ),
                        None,
                        None,
                        None,
                    )
                    .await;
                    return;
                }
                Ok(Err("quota")) => {
                    tg.send_message(
                        &format!("🚫 ظرفیت استفاده از بخش «{safe_title}» تکمیل شده است."),
                        None,
                        None,
                        None,
                    )
                    .await;
                    return;
                }
                Ok(Err(_)) | Err(_) => {
                    tg.send_message(
                        "❌ خطای موقت در پردازش درخواست. لطفاً دوباره تلاش کنید.",
                        None,
                        None,
                        None,
                    )
                    .await;
                    return;
                }
            }
        }

        match node.node_type.as_str() {
            "submenu" => {
                self.send_menu(
                    tg,
                    bot,
                    member,
                    up,
                    Some(node.id),
                    from_inline && node.auto_edit,
                    Some(node),
                )
                .await;
            }
            "coins" => {
                self.send_coins_card(tg, bot, member).await;
            }
            "wheel" => {
                self.spin_member_wheel(tg, bot, member).await;
            }
            "support" => {
                member.step = Some("child_support".to_string());
                member.step_payload = None;
                if let Err(e) = self
                    .repo
                    .update_member_step(member.id, Some("child_support"), None)
                    .await
                {
                    log_db_warn("child.node.support_step", &e);
                }
                let prompt = node
                    .response_text
                    .as_deref()
                    .filter(|s| !s.is_empty())
                    .unwrap_or("💬 پیام خود را بنویسید تا برای مدیر ارسال شود:");
                let text =
                    fill_child_text(&self.repo, &self.config.site_url, bot, member, up, prompt)
                        .await;
                let kb = Keyboards::reply(vec![
                    vec![json!({"text": "↪ بازگشت به منوی قبل"})],
                    vec![json!({"text": "🏠 منوی اصلی"})],
                ]);
                tg.send_message(&text, Some(&kb), None, None).await;
            }
            "ai_chat" => {
                let payload_str = json!({"node_id": node.id, "interaction_id": null}).to_string();
                member.step = Some("child_ai".to_string());
                member.step_payload = Some(payload_str.clone());
                if let Err(e) = self
                    .repo
                    .update_member_step(member.id, Some("child_ai"), Some(&payload_str))
                    .await
                {
                    log_db_warn("child.node.ai_step", &e);
                }
                let prompt = node
                    .response_text
                    .as_deref()
                    .filter(|s| !s.is_empty())
                    .unwrap_or("🤖 سلام! سوال یا پیام خود را بنویسید تا دستیار هوشمند پاسخ دهد:");
                let text =
                    fill_child_text(&self.repo, &self.config.site_url, bot, member, up, prompt)
                        .await;
                let kb = Keyboards::reply(vec![vec![
                    json!({"text": "↪ بازگشت به منوی قبل"}),
                    json!({"text": "🏠 منوی اصلی"}),
                ]]);
                tg.send_message(&text, Some(&kb), None, None).await;
            }
            "bundle" => {
                if let Some(bid) = node.bundle_id {
                    if let Ok(Some(bundle)) = self.repo.find_bundle_by_id(bid).await {
                        if bundle.bot_id == Some(bot.id) {
                            self.deliver_child_bundle(tg, bot, member, up, &bundle.code)
                                .await;
                            return;
                        }
                    }
                }
                self.send_default_node_message(tg, bot, member, up, node, from_inline)
                    .await;
            }
            "url" => {
                if let Some(url) = node.url.as_deref().filter(|u| is_safe_url(u)) {
                    let msg = match node.response_text.as_deref().filter(|s| !s.is_empty()) {
                        Some(tpl) => {
                            fill_child_text(&self.repo, &self.config.site_url, bot, member, up, tpl)
                                .await
                        }
                        None => format!("🔗 {safe_title}"),
                    };
                    let kb = Keyboards::inline(vec![vec![json!({
                        "text": format!("{} ↗", node.title),
                        "url": url.trim(),
                    })]]);
                    let res = tg.send_message(&msg, Some(&kb), None, None).await;
                    self.maybe_schedule_child_delete(bot, up.chat_id, res.message_id())
                        .await;
                    return;
                }
                self.send_default_node_message(tg, bot, member, up, node, from_inline)
                    .await;
            }
            "rss" | "api" | "leaderboard" | "chart" | "channel_search" | "utility" | "wallet"
            | "withdraw" | "db_inc" => {
                self.execute_extended_node(tg, bot, member, up, node).await;
            }
            _ => {
                self.send_default_node_message(tg, bot, member, up, node, from_inline)
                    .await;
            }
        }
    }

    async fn send_default_node_message(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &BotMember,
        up: &TelegramUpdate,
        node: &BotNode,
        from_inline: bool,
    ) {
        let tpl = node
            .response_text
            .as_deref()
            .filter(|s| !s.is_empty())
            .unwrap_or(&node.title);
        let text = fill_child_text(&self.repo, &self.config.site_url, bot, member, up, tpl).await;
        let nodes = self
            .repo
            .active_nodes_cached(bot.id)
            .await
            .unwrap_or_default();
        let inline = build_inline_children_keyboard(&nodes, Some(node.id), node.parent_id);

        if from_inline && node.auto_edit {
            if let Some(mid) = up.message_id {
                tg.edit_message_text(mid, &text, inline.as_deref(), None)
                    .await;
                return;
            }
        }
        let res = tg.send_message(&text, inline.as_deref(), None, None).await;
        self.maybe_schedule_child_delete(bot, up.chat_id, res.message_id())
            .await;
    }

    async fn execute_extended_node(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &mut BotMember,
        up: &TelegramUpdate,
        node: &BotNode,
    ) {
        let safe_title = escape_html(&node.title);
        let safe_bot_name = escape_html(&bot.name);
        let payload = node.payload_json.as_ref();

        match node.node_type.as_str() {
            "rss" => {
                let url = node
                    .url
                    .as_deref()
                    .filter(|s| !s.is_empty())
                    .or_else(|| payload.and_then(|p| p.get("url")).and_then(Value::as_str))
                    .unwrap_or("");
                match self.feeds.fetch_rss_summary(url, 5).await {
                    Ok(items) if items.is_empty() => {
                        tg.send_message(
                            &format!("📰 <b>{safe_title}</b>\n\nموردی در این فید یافت نشد."),
                            None,
                            None,
                            None,
                        )
                        .await;
                    }
                    Ok(items) => {
                        let mut lines = vec![format!("📰 <b>{safe_title}</b>")];
                        for it in items {
                            let t = escape_html(&it.title);
                            if is_safe_url(&it.link) {
                                let l = escape_html(&it.link);
                                lines.push(format!("• <a href=\"{l}\">{t}</a>"));
                            } else {
                                lines.push(format!("• {t}"));
                            }
                        }
                        let res = tg.send_message(&lines.join("\n\n"), None, None, None).await;
                        self.maybe_schedule_child_delete(bot, up.chat_id, res.message_id())
                            .await;
                    }
                    Err(e) => {
                        tg.send_message(&format!("❌ {}", escape_html(&e)), None, None, None)
                            .await;
                    }
                }
            }
            "api" => {
                let url = node
                    .url
                    .as_deref()
                    .filter(|s| !s.is_empty())
                    .or_else(|| payload.and_then(|p| p.get("url")).and_then(Value::as_str))
                    .unwrap_or("");
                let msg = match self.feeds.fetch_api_text(url).await {
                    Ok(body) => format!("🌐 <b>{safe_title}</b>\n\n{}", escape_html(&body)),
                    Err(err) => format!("❌ {}", escape_html(&err)),
                };
                let res = tg.send_message(&msg, None, None, None).await;
                self.maybe_schedule_child_delete(bot, up.chat_id, res.message_id())
                    .await;
            }
            "leaderboard" => {
                let metric = match payload
                    .and_then(|p| p.get("metric"))
                    .and_then(Value::as_str)
                {
                    Some("score") => "score",
                    _ => "coins",
                };
                let lb = format_leaderboard(&self.repo, bot, metric).await;
                let res = tg.send_message(&lb, None, None, None).await;
                self.maybe_schedule_child_delete(bot, up.chat_id, res.message_id())
                    .await;
            }
            "chart" => {
                let stats = self.repo.bot_member_stats(bot.id).await.unwrap_or(
                    haji_domain::models::BotMemberStats {
                        mem_count: 0,
                        total_coins: 0,
                        total_refs: 0,
                    },
                );
                let nod_count = self.repo.count_bot_nodes(bot.id).await.unwrap_or(0);
                let title = if bot.username.is_empty() {
                    "BOT STATS".to_string()
                } else {
                    bot.username.to_uppercase()
                };
                let png = render_bar_chart_png(
                    &[
                        ("MEM", stats.mem_count),
                        ("NOD", nod_count),
                        ("COI", stats.total_coins),
                        ("REF", stats.total_refs),
                    ],
                    &title,
                );
                let caption = format!(
                    "📊 <b>آمار زندهٔ {safe_bot_name}</b>\n👥 اعضا: {} | 🧩 دکمه‌ها: {}\n🪙 کل سکه‌ها: {} | 🔗 کل دعوت‌ها: {}",
                    number_format(stats.mem_count),
                    number_format(nod_count),
                    number_format(stats.total_coins),
                    number_format(stats.total_refs),
                );
                let res = tg
                    .send_photo_bytes(up.chat_id, png, "stats-chart.png", Some(&caption), None)
                    .await;
                self.maybe_schedule_child_delete(bot, up.chat_id, res.message_id())
                    .await;
            }
            "channel_search" => {
                let raw_ch = node
                    .trigger_value
                    .as_deref()
                    .filter(|s| !s.trim().is_empty())
                    .or_else(|| {
                        payload
                            .and_then(|p| p.get("channel"))
                            .and_then(Value::as_str)
                    })
                    .or_else(|| bot.setting_str("default_search_channel"))
                    .unwrap_or("");
                let channel = raw_ch.trim().trim_start_matches('@');
                if channel.is_empty() {
                    tg.send_message(
                        "❌ کانال پیش‌فرض برای این دکمه تنظیم نشده است.",
                        None,
                        None,
                        None,
                    )
                    .await;
                    return;
                }
                member.step = Some("child_chsearch".to_string());
                member.step_payload = Some(channel.to_string());
                if let Err(e) = self
                    .repo
                    .update_member_step(member.id, Some("child_chsearch"), Some(channel))
                    .await
                {
                    log_db_warn("child.chsearch.step", &e);
                }
                let kb = Keyboards::reply(vec![
                    vec![json!({"text": "↪ بازگشت به منوی قبل"})],
                    vec![json!({"text": "🏠 منوی اصلی"})],
                ]);
                tg.send_message(
                    &format!(
                        "🔍 عبارت مورد نظر برای جستجو در کانال @{} را ارسال کنید:",
                        escape_html(channel)
                    ),
                    Some(&kb),
                    None,
                    None,
                )
                .await;
            }
            "utility" => {
                let action = payload
                    .and_then(|p| p.get("action"))
                    .and_then(Value::as_str)
                    .unwrap_or("menu");
                if action == "eid" {
                    let c = eid_countdown(Utc::now());
                    tg.send_message(
                        &format!(
                            "🎊 تا نوروز {}: <b>{}</b> روز و <b>{}</b> ساعت باقی مانده است.",
                            c.target_jalali, c.days, c.hours
                        ),
                        None,
                        None,
                        None,
                    )
                    .await;
                    return;
                }
                let msg = match node.response_text.as_deref().filter(|s| !s.is_empty()) {
                    Some(tpl) => {
                        fill_child_text(&self.repo, &self.config.site_url, bot, member, up, tpl)
                            .await
                    }
                    None => format!(
                        "🧰 <b>ابزارهای هوشمند {safe_bot_name}</b>\n\n\
                         • <code>meli 0012345678</code> — اعتبارسنجی کد ملی\n\
                         • <code>font HajiBot</code> — ۶ فونت زیبا\n\
                         • <code>finglish salam</code> — تبدیل فینگلیش\n\
                         • <code>eid</code> — شمارشگر نوروز"
                    ),
                };
                tg.send_message(&msg, None, None, None).await;
            }
            "wallet" => {
                member.step = Some("child_wallet".to_string());
                member.step_payload = None;
                if let Err(e) = self
                    .repo
                    .update_member_step(member.id, Some("child_wallet"), None)
                    .await
                {
                    log_db_warn("child.wallet.step", &e);
                }
                let cur = escape_html(
                    member
                        .wallet_address
                        .as_deref()
                        .filter(|s| !s.is_empty())
                        .unwrap_or("ثبت نشده"),
                );
                let prompt_tpl = node
                    .response_text
                    .as_deref()
                    .filter(|s| !s.is_empty())
                    .unwrap_or("💼 آدرس کیف پول خود (TRX / TRC20 / TON) را وارد و ارسال کنید:");
                let prompt = fill_child_text(
                    &self.repo,
                    &self.config.site_url,
                    bot,
                    member,
                    up,
                    prompt_tpl,
                )
                .await;
                let kb = Keyboards::reply(vec![
                    vec![json!({"text": "↪ بازگشت به منوی قبل"})],
                    vec![json!({"text": "🏠 منوی اصلی"})],
                ]);
                tg.send_message(
                    &format!("{prompt}\n\nآدرس فعلی: <code>{cur}</code>"),
                    Some(&kb),
                    None,
                    None,
                )
                .await;
            }
            "withdraw" => {
                let min = bot.setting_i64("min_withdraw", 50).max(1);
                if member.wallet_address.as_deref().unwrap_or("").is_empty() {
                    tg.send_message(
                        "❌ ابتدا از بخش «ثبت آدرس کیف پول» ولت خود را وارد کنید.",
                        None,
                        None,
                        None,
                    )
                    .await;
                    return;
                }
                if member.coins < min {
                    tg.send_message(
                        &format!(
                            "❌ حداقل موجودی برای ثبت برداشت {} سکه است (موجودی فعلی: {}).",
                            number_format(min),
                            number_format(member.coins)
                        ),
                        None,
                        None,
                        None,
                    )
                    .await;
                    return;
                }
                member.step = Some("child_withdraw".to_string());
                member.step_payload = None;
                if let Err(e) = self
                    .repo
                    .update_member_step(member.id, Some("child_withdraw"), None)
                    .await
                {
                    log_db_warn("child.withdraw.step", &e);
                }
                let safe_wallet = escape_html(member.wallet_address.as_deref().unwrap_or(""));
                let kb = Keyboards::reply(vec![
                    vec![json!({"text": "↪ بازگشت به منوی قبل"})],
                    vec![json!({"text": "🏠 منوی اصلی"})],
                ]);
                tg.send_message(
                    &format!(
                        "💸 موجودی قابل برداشت: <b>{}</b>\nکیف پول: <code>{safe_wallet}</code>\n\nمقدار مورد نظر (حداقل {}) را به عدد ارسال کنید:",
                        number_format(member.coins),
                        number_format(min)
                    ),
                    Some(&kb),
                    None,
                    None,
                )
                .await;
            }
            "db_inc" => {
                let scope = match payload.and_then(|p| p.get("scope")).and_then(Value::as_str) {
                    Some("global") => "global",
                    Some("member") => "member",
                    _ => "score",
                };
                let raw_key = node
                    .trigger_value
                    .as_deref()
                    .filter(|s| !s.is_empty())
                    .or_else(|| payload.and_then(|p| p.get("key")).and_then(Value::as_str))
                    .unwrap_or("POINTS");
                let key: String = raw_key
                    .chars()
                    .filter(|c| c.is_ascii_alphanumeric() || *c == '_')
                    .collect::<String>()
                    .to_uppercase();
                let key = if key.is_empty() {
                    "POINTS".to_string()
                } else {
                    key
                };
                let delta = payload
                    .and_then(|p| p.get("delta"))
                    .and_then(Value::as_i64)
                    .unwrap_or(1);
                let target_member_id = if scope == "global" {
                    None
                } else {
                    Some(member.id)
                };

                let new_val = self
                    .repo
                    .increment_kv_entry(bot.id, scope, &key, target_member_id, delta)
                    .await
                    .unwrap_or(delta);
                if scope == "score" {
                    member.score = self
                        .repo
                        .add_member_score(member.id, delta)
                        .await
                        .unwrap_or_else(|_| member.score.saturating_add(delta));
                }

                let default_tpl =
                    format!("✅ مقدار «{key}» با موفقیت به‌روزرسانی شد! مقدار فعلی: {new_val}");
                let tpl = node
                    .response_text
                    .as_deref()
                    .filter(|s| !s.is_empty())
                    .unwrap_or(&default_tpl);
                let rendered =
                    fill_child_text(&self.repo, &self.config.site_url, bot, member, up, tpl)
                        .await
                        .replace("{VAL}", &new_val.to_string());
                tg.send_message(&rendered, None, None, None).await;
            }
            _ => {}
        }
    }

    pub(crate) async fn maybe_schedule_child_delete(
        &self,
        bot: &ManagedBot,
        chat_id: i64,
        message_id: Option<i64>,
    ) {
        let seconds = bot.setting_i64("message_autodel_seconds", 0);
        if seconds > 0 {
            if let Some(mid) = message_id {
                if let Err(e) = self
                    .repo
                    .insert_scheduled_deletion(
                        Some(bot.id),
                        chat_id,
                        mid,
                        "delete",
                        Utc::now() + Duration::seconds(seconds),
                    )
                    .await
                {
                    log_db_warn("child.schedule_delete", &e);
                }
            }
        }
    }
}
