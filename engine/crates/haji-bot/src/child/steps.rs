use std::sync::OnceLock;

use chrono::Utc;
use haji_domain::crypto::constant_time_eq;
use haji_domain::jalali::{eid_countdown, normalize_digits};
use haji_domain::models::{BotMember, ManagedBot};
use haji_domain::telegram::{Keyboards, TelegramUpdate};
use haji_domain::text::{
    escape_html, finglish_to_persian, number_format, strip_tags, stylize_font, validate_meli_code,
};
use haji_infra::db::pool::log_db_warn;
use haji_infra::telegram::TelegramApi;
use regex::Regex;
use serde_json::{json, Value};

use super::gates::{bot_join_ok, send_join_prompt};
use super::menu::build_reply_keyboard;
use super::nodes::normalize_channel_id;
use super::ChildBotEngine;

fn is_safe_url(u: &str) -> bool {
    let low = u.trim().to_ascii_lowercase();
    low.starts_with("https://") || low.starts_with("http://") || low.starts_with("tg://")
}

impl ChildBotEngine {
    pub(crate) async fn handle_interactive_steps(
        &self,
        tg: &TelegramApi,
        bot: &ManagedBot,
        member: &mut BotMember,
        up: &TelegramUpdate,
    ) -> bool {
        let text = up.text.trim();
        let Some(step) = member.step.clone() else {
            return false;
        };

        // SECURITY: Re-verify force-join on ALL active interactive steps so users who leave
        // required channels cannot keep using AI chat, withdrawals, support, search, or locked nodes!
        if up.is_private()
            && matches!(
                step.as_str(),
                "child_bundle_pass"
                    | "child_support"
                    | "child_node_code"
                    | "child_wallet"
                    | "child_withdraw"
                    | "child_ai"
                    | "child_chsearch"
            )
            && !bot_join_ok(&self.repo, tg, bot, up.from_id, false).await
        {
            let cb = match step.as_str() {
                "child_bundle_pass" => {
                    let code = member.step_payload.as_deref().unwrap_or("");
                    if !code.is_empty() {
                        format!("cjoin|dl:{code}")
                    } else {
                        "cjoin|".to_string()
                    }
                }
                "child_node_code" => {
                    let nid = member.step_payload.as_deref().unwrap_or("");
                    if !nid.is_empty() {
                        format!("cjoin|{nid}")
                    } else {
                        "cjoin|".to_string()
                    }
                }
                _ => "cjoin|".to_string(),
            };
            send_join_prompt(&self.repo, tg, bot, &cb).await;
            return true;
        }

        let nodes = self
            .repo
            .active_nodes_cached(bot.id)
            .await
            .unwrap_or_default();

        match step.as_str() {
            "child_bundle_pass" => {
                let code = member.step_payload.clone().unwrap_or_default();
                let found = if code.is_empty() {
                    None
                } else {
                    self.repo
                        .find_active_bundle_by_code(&code, Some(bot.id))
                        .await
                        .ok()
                        .flatten()
                };
                let Some((bundle, items)) = found else {
                    member.step = None;
                    member.step_payload = None;
                    let _ = self.repo.update_member_step(member.id, None, None).await;
                    tg.send_message("❌ این بسته دیگر در دسترس نیست.", None, None, None)
                        .await;
                    return true;
                };
                if !self.delivery.verify_password(&bundle, text).await {
                    tg.send_message(
                        "❌ رمز عبور اشتباه است. دوباره تلاش کنید یا «🏠 منوی اصلی» را بزنید.",
                        None,
                        None,
                        None,
                    )
                    .await;
                    return true;
                }
                member.step = None;
                member.step_payload = None;
                if let Err(e) = self.repo.update_member_step(member.id, None, None).await {
                    log_db_warn("child.bundle_pass.clear", &e);
                }
                if !bot_join_ok(&self.repo, tg, bot, up.from_id, false).await {
                    send_join_prompt(&self.repo, tg, bot, &format!("cjoin|dl:{code}")).await;
                    return true;
                }
                if bundle.is_limit_reached() {
                    tg.send_message(
                        "😕 متأسفیم! محدودیت دانلود این رسانه به پایان رسیده است.",
                        None,
                        None,
                        None,
                    )
                    .await;
                    return true;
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
                true
            }
            "child_support" => {
                member.step = None;
                member.step_payload = None;
                if let Err(e) = self.repo.update_member_step(member.id, None, None).await {
                    log_db_warn("child.support.clear", &e);
                }
                let msg_text = if text.is_empty() {
                    "📎 پیام رسانه‌ای"
                } else {
                    text
                };
                let body: String = msg_text.chars().take(4000).collect();
                if let Err(e) = self
                    .repo
                    .insert_bot_support_message(bot.id, member.id, "member", &body)
                    .await
                {
                    log_db_warn("child.support.insert", &e);
                }

                if let Some(owner_tg) = bot.owner_telegram_id.filter(|&id| id > 0) {
                    let safe_bot = escape_html(&bot.name);
                    let safe_name = escape_html(if member.name.is_empty() {
                        "کاربر"
                    } else {
                        &member.name
                    });
                    let safe_body = escape_html(&body);
                    tg.send_message(
                        &format!(
                            "💬 <b>پیام پشتیبانی جدید در {safe_bot}</b>\n👤 فرستنده: {safe_name} (<code>{}</code>)\n\n{safe_body}",
                            member.user_telegram_id
                        ),
                        None,
                        None,
                        Some(owner_tg),
                    )
                    .await;
                }
                let kb = build_reply_keyboard(&nodes, member.current_menu_id);
                tg.send_message(
                    "✅ پیام شما در صندوق پشتیبانی ربات ثبت شد و برای مدیر ارسال گردید.",
                    Some(&kb),
                    None,
                    None,
                )
                .await;
                true
            }
            "child_node_code" => {
                let node_id: i64 = member
                    .step_payload
                    .as_deref()
                    .and_then(|s| s.parse().ok())
                    .unwrap_or(0);
                let found = nodes.iter().find(|n| n.id == node_id).cloned();
                let Some(node) = found else {
                    member.step = None;
                    member.step_payload = None;
                    let _ = self.repo.update_member_step(member.id, None, None).await;
                    return false;
                };
                let Some(expected) = node.lock_code.as_deref() else {
                    member.step = None;
                    member.step_payload = None;
                    let _ = self.repo.update_member_step(member.id, None, None).await;
                    return false;
                };
                if !text.is_empty() && constant_time_eq(expected, text) {
                    member.step = None;
                    member.step_payload = None;
                    let _ = self.repo.update_member_step(member.id, None, None).await;
                    self.execute_node(tg, bot, member, up, &node, false, true)
                        .await;
                    return true;
                }
                tg.send_message(
                    "❌ رمز واردشده اشتباه است. دوباره تلاش کنید یا «🏠 منوی اصلی» را بزنید.",
                    None,
                    None,
                    None,
                )
                .await;
                true
            }
            "child_wallet" => {
                let clean = strip_tags(text).trim().to_string();
                let len = clean.chars().count();
                if !(6..=160).contains(&len) {
                    tg.send_message(
                        "❌ طول آدرس کیف پول معتبر نیست (بین ۶ تا ۱۶۰ کاراکتر وارد کنید).",
                        None,
                        None,
                        None,
                    )
                    .await;
                    return true;
                }
                member.wallet_address = Some(clean.clone());
                member.step = None;
                member.step_payload = None;
                if let Err(e) = self.repo.update_member_state(member).await {
                    log_db_warn("child.wallet.save", &e);
                }
                let kb = build_reply_keyboard(&nodes, member.current_menu_id);
                tg.send_message(
                    &format!(
                        "✅ آدرس کیف پول شما ثبت شد:\n<code>{}</code>",
                        escape_html(&clean)
                    ),
                    Some(&kb),
                    None,
                    None,
                )
                .await;
                true
            }
            "child_withdraw" => {
                let digits: String = normalize_digits(text)
                    .chars()
                    .filter(|c| c.is_ascii_digit())
                    .collect();
                let amount: i64 = digits.parse().unwrap_or(0);
                let min = bot.setting_i64("min_withdraw", 50).max(1);
                if amount < min {
                    tg.send_message(
                        &format!("❌ حداقل مبلغ قابل برداشت {} است.", number_format(min)),
                        None,
                        None,
                        None,
                    )
                    .await;
                    return true;
                }
                let wallet = match member.wallet_address.as_deref().filter(|w| !w.is_empty()) {
                    Some(w) => w.to_string(),
                    None => {
                        member.step = None;
                        member.step_payload = None;
                        let _ = self.repo.update_member_step(member.id, None, None).await;
                        tg.send_message("❌ ابتدا آدرس کیف پول خود را ثبت کنید.", None, None, None)
                            .await;
                        return true;
                    }
                };

                // Transactional coin debit + step clear + claim insert (zero coin loss on DB failure!)
                match self
                    .repo
                    .debit_and_insert_airdrop_claim(bot.id, member.id, &wallet, amount)
                    .await
                {
                    Ok(Some((claim_id, new_bal))) => {
                        member.coins = new_bal;
                        member.step = None;
                        member.step_payload = None;
                        let kb = build_reply_keyboard(&nodes, member.current_menu_id);
                        tg.send_message(
                            &format!(
                                "☑️ درخواست برداشت به مقدار <b>{}</b> برای کیف پول <code>{}</code> ثبت شد (#{claim_id}).",
                                number_format(amount),
                                escape_html(&wallet)
                            ),
                            Some(&kb),
                            None,
                            None,
                        )
                        .await;
                    }
                    Ok(None) => {
                        tg.send_message(
                            &format!(
                                "❌ موجودی شما کافی نیست (موجودی فعلی: {}).",
                                number_format(member.coins)
                            ),
                            None,
                            None,
                            None,
                        )
                        .await;
                    }
                    Err(e) => {
                        log_db_warn("child.withdraw.tx", &e);
                        tg.send_message(
                            "❌ خطای موقت در ثبت درخواست برداشت رخ داد (هیچ سکه‌ای کسر نشد). لطفاً دوباره تلاش کنید.",
                            None,
                            None,
                            None,
                        )
                        .await;
                    }
                }
                true
            }
            "child_ai" => {
                let state: Value = member
                    .step_payload
                    .as_deref()
                    .and_then(|s| serde_json::from_str(s).ok())
                    .unwrap_or(Value::Null);
                let node_id = state.get("node_id").and_then(Value::as_i64).unwrap_or(0);
                let prev_id = state.get("interaction_id").and_then(Value::as_str);

                let Some(ai_node) = nodes
                    .iter()
                    .find(|n| n.id == node_id && n.node_type == "ai_chat")
                    .cloned()
                else {
                    member.step = None;
                    member.step_payload = None;
                    let _ = self.repo.update_member_step(member.id, None, None).await;
                    return false;
                };

                // SECURITY: Re-verify `expires_at` and `required_channel` on every AI chat turn!
                if let Some(exp) = ai_node.expires_at {
                    if exp <= Utc::now() {
                        member.step = None;
                        member.step_payload = None;
                        let _ = self.repo.update_member_step(member.id, None, None).await;
                        let safe_title = escape_html(&ai_node.title);
                        tg.send_message(
                            &format!("⏳ زمان استفاده از بخش «{safe_title}» به پایان رسیده است."),
                            None,
                            None,
                            None,
                        )
                        .await;
                        return true;
                    }
                }

                if let Some(raw_ch) = ai_node
                    .required_channel
                    .as_deref()
                    .map(str::trim)
                    .filter(|s| !s.is_empty())
                {
                    let norm_ch = normalize_channel_id(raw_ch);
                    let scope = format!("node_{}", ai_node.id);
                    if !tg
                        .is_member_joined_cached(&norm_ch, up.from_id, false, &scope)
                        .await
                    {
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
                            "text": "✅ عضو شدم، ادامه بده",
                            "callback_data": format!("cnode|{}", ai_node.id),
                        })]);
                        let safe_title = escape_html(&ai_node.title);
                        let safe_ch = escape_html(&norm_ch);
                        tg.send_message(
                            &format!("🔐 برای ادامهٔ گفتگو در «{safe_title}» باید عضو کانال <code>{safe_ch}</code> باشید:"),
                            Some(&Keyboards::inline(rows)),
                            None,
                            None,
                        )
                        .await;
                        return true;
                    }
                }

                if text.is_empty() {
                    tg.send_message(
                        "💬 لطفاً پیام خود را به‌صورت متنی ارسال کنید یا با «🏠 منوی اصلی» خارج شوید.",
                        None,
                        None,
                        None,
                    )
                    .await;
                    return true;
                }

                let per_turn = ai_node
                    .payload_json
                    .as_ref()
                    .and_then(|p| p.get("ai_turn_cost"))
                    .and_then(Value::as_i64)
                    .unwrap_or(0)
                    .max(0);
                if per_turn > 0 {
                    match self
                        .repo
                        .atomic_debit_member_coins(member.id, per_turn)
                        .await
                        .unwrap_or(None)
                    {
                        Some(new_bal) => member.coins = new_bal,
                        None => {
                            tg.send_message(
                                &format!(
                                    "❌ برای ارسال هر پیام به دستیار هوشمند حداقل {} سکه نیاز است (موجودی: {}).",
                                    number_format(per_turn),
                                    number_format(member.coins)
                                ),
                                None,
                                None,
                                None,
                            )
                            .await;
                            return true;
                        }
                    }
                }

                let res = self
                    .ai
                    .reply(bot, &ai_node, text, prev_id, tg.is_sandbox())
                    .await;
                if res.ok {
                    if let Some(iid) = &res.interaction_id {
                        let next_payload =
                            json!({"node_id": ai_node.id, "interaction_id": iid}).to_string();
                        member.step = Some("child_ai".to_string());
                        member.step_payload = Some(next_payload.clone());
                        if let Err(e) = self
                            .repo
                            .update_member_step(member.id, Some("child_ai"), Some(&next_payload))
                            .await
                        {
                            log_db_warn("child.ai.save_interaction", &e);
                        }
                    }
                } else if per_turn > 0 {
                    // Refund coins when AI API fails so users are never charged for outages!
                    if let Ok(refunded) = self.repo.add_member_coins(member.id, per_turn).await {
                        member.coins = refunded;
                    }
                }
                let kb = Keyboards::reply(vec![vec![
                    json!({"text": "↪ بازگشت به منوی قبل"}),
                    json!({"text": "🏠 منوی اصلی"}),
                ]]);
                tg.send_message(&escape_html(&res.text), Some(&kb), None, None)
                    .await;
                true
            }
            "child_chsearch" => {
                let channel = member
                    .step_payload
                    .as_deref()
                    .filter(|s| !s.is_empty())
                    .or_else(|| bot.setting_str("default_search_channel"))
                    .unwrap_or("")
                    .to_string();
                member.step = None;
                member.step_payload = None;
                let _ = self.repo.update_member_step(member.id, None, None).await;
                let kb = build_reply_keyboard(&nodes, member.current_menu_id);

                match self.feeds.search_telegram_channel(&channel, text).await {
                    Ok(results) => {
                        let safe_ch = escape_html(&channel);
                        let mut lines = vec![format!(
                            "🔍 <b>نتایج جستجو در @{safe_ch} ({} مورد):</b>",
                            results.len()
                        )];
                        for (idx, item) in results.into_iter().take(5).enumerate() {
                            let excerpt = if item.excerpt.is_empty() {
                                "مشاهده پست".to_string()
                            } else {
                                escape_html(&item.excerpt)
                            };
                            let safe_url = escape_html(&item.url);
                            lines
                                .push(format!("{}. <a href=\"{safe_url}\">{excerpt}</a>", idx + 1));
                        }
                        tg.send_message(&lines.join("\n\n"), Some(&kb), None, None)
                            .await;
                    }
                    Err(e) => {
                        tg.send_message(&format!("❌ {}", escape_html(&e)), Some(&kb), None, None)
                            .await;
                    }
                }
                true
            }
            _ => false,
        }
    }

    pub(crate) async fn handle_utility_text(&self, tg: &TelegramApi, up: &TelegramUpdate) -> bool {
        let text = up.text.trim();
        if up.command == "eid" || text.eq_ignore_ascii_case("eid") {
            let c = eid_countdown(Utc::now());
            tg.send_message(
                &format!(
                    "🎊 تا نوروز {}:\n<b>{}</b> روز و <b>{}</b> ساعت و <b>{}</b> دقیقه و <b>{}</b> ثانیه مانده است.",
                    c.target_jalali, c.days, c.hours, c.minutes, c.seconds
                ),
                None,
                None,
                None,
            )
            .await;
            return true;
        }

        static MELI_RE: OnceLock<Regex> = OnceLock::new();
        static FONT_RE: OnceLock<Regex> = OnceLock::new();
        static FING_RE: OnceLock<Regex> = OnceLock::new();

        if let Some(cap) = MELI_RE
            .get_or_init(|| Regex::new(r"(?i)^(meli|codemeli)\s+(\S+)$").unwrap())
            .captures(text)
        {
            let res = validate_meli_code(&cap[2]);
            tg.send_message(
                &format!(
                    "🪪 بررسی کد ملی <code>{}</code>:\n{}",
                    escape_html(&res.normalized),
                    escape_html(&res.message)
                ),
                None,
                None,
                None,
            )
            .await;
            return true;
        }

        if let Some(cap) = FONT_RE
            .get_or_init(|| Regex::new(r"(?i)^font\s+(.+)$").unwrap())
            .captures(text)
        {
            let styles = stylize_font(&cap[1]);
            let mut lines = vec![format!(
                "💠 <b>فونت‌های آماده برای «{}»:</b>",
                escape_html(&cap[1])
            )];
            for (name, styled) in styles {
                lines.push(format!(
                    "• {}: <code>{}</code>",
                    escape_html(name),
                    escape_html(&styled)
                ));
            }
            tg.send_message(&lines.join("\n"), None, None, None).await;
            return true;
        }

        if let Some(cap) = FING_RE
            .get_or_init(|| Regex::new(r"(?i)^finglish\s+(.+)$").unwrap())
            .captures(text)
        {
            let conv = escape_html(&finglish_to_persian(&cap[1]));
            tg.send_message(
                &format!("📝 تبدیل تقریبی فینگلیش:\n<b>{conv}</b>"),
                None,
                None,
                None,
            )
            .await;
            return true;
        }

        false
    }
}
