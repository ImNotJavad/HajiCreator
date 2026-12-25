use std::sync::OnceLock;

use chrono::Utc;
use haji_domain::jalali::normalize_digits;
use haji_domain::models::{BotMember, ManagedBot};
use haji_domain::telegram::{Keyboards, TelegramUpdate, UpdateKind};
use haji_domain::text::escape_html;
use haji_domain::visual::{generate_captcha_code, render_captcha_png};
use haji_infra::db::pool::log_db_warn;
use haji_infra::db::Repository;
use haji_infra::telegram::TelegramApi;
use regex::Regex;
use serde_json::{json, Value};

pub async fn bot_join_ok(
    repo: &Repository,
    tg: &TelegramApi,
    bot: &ManagedBot,
    user_id: i64,
    bypass_cache: bool,
) -> bool {
    let locks = match repo.active_join_locks_cached(Some(bot.id)).await {
        Ok(l) => l,
        Err(e) => {
            log_db_warn("bot_join_ok.active_locks", &e);
            return false; // Fail-closed on DB error
        }
    };
    let scope = format!("bot_{}", bot.id);
    for lock in &locks {
        if !tg
            .is_member_joined_cached(
                &lock.normalized_telegram_id(),
                user_id,
                bypass_cache,
                &scope,
            )
            .await
        {
            return false;
        }
    }
    true
}

pub async fn send_join_prompt(
    repo: &Repository,
    tg: &TelegramApi,
    bot: &ManagedBot,
    callback_data: &str,
) {
    let locks = repo
        .active_join_locks_cached(Some(bot.id))
        .await
        .unwrap_or_default();
    let mut rows: Vec<Vec<Value>> = Vec::new();
    for lock in &locks {
        let mut url = lock.public_url();
        if url.is_none() && lock.is_numeric_id() {
            if let Some(chat) = tg.get_chat(&lock.normalized_telegram_id()).await {
                if let Some(inv) = chat.get("invite_link").and_then(Value::as_str) {
                    if !inv.is_empty() {
                        if let Err(e) = repo
                            .update_lock_invite_link(lock.id, Some(bot.id), inv)
                            .await
                        {
                            log_db_warn("send_join_prompt.save_invite", &e);
                        }
                        url = Some(inv.to_string());
                    }
                }
            }
        }
        if let Some(u) = url {
            rows.push(vec![json!({
                "text": format!("عضویت در {}", lock.channel_identifier),
                "url": u,
            })]);
        }
    }
    rows.push(vec![json!({
        "text": "✅ عضو شدم",
        "callback_data": callback_data,
    })]);
    tg.send_message(
        "🔐 برای ادامه در کانال‌های زیر عضو شوید و سپس دکمهٔ «✅ عضو شدم» را بزنید:",
        Some(&Keyboards::inline(rows)),
        None,
        None,
    )
    .await;
}

pub enum GateOutcome {
    Passed,
    Blocked,
    /// User just completed the final security gate; carries any preserved deferred action (`ref:{id}` or `dl:{code}`).
    Verified(Option<String>),
}

fn captcha_style(bot: &ManagedBot) -> u8 {
    if bot.setting_i64("captcha_style", 1) == 2 {
        2
    } else {
        1
    }
}

fn encode_captcha_payload(code: &str, pending: Option<&str>) -> String {
    match pending.map(str::trim).filter(|s| !s.is_empty()) {
        Some(p) => format!("{code}|{p}"),
        None => code.to_string(),
    }
}

fn decode_captcha_payload(raw: Option<&str>) -> (String, Option<String>) {
    let s = raw.unwrap_or("").trim();
    if let Some((code, pending)) = s.split_once('|') {
        let p = pending.trim();
        (
            code.trim().to_uppercase(),
            if p.is_empty() {
                None
            } else {
                Some(p.to_string())
            },
        )
    } else {
        (s.to_uppercase(), None)
    }
}

pub async fn check_security_gates(
    repo: &Repository,
    tg: &TelegramApi,
    bot: &ManagedBot,
    member: &mut BotMember,
    up: &TelegramUpdate,
    pending_action: Option<&str>,
) -> GateOutcome {
    let clean_pending = pending_action
        .map(str::trim)
        .filter(|s| !s.is_empty())
        .map(ToString::to_string);

    if member.step.as_deref() == Some("child_captcha") {
        let (expected, existing_pending) = decode_captcha_payload(member.step_payload.as_deref());
        let has_new_pending = clean_pending.is_some();
        let carried = clean_pending.or(existing_pending);

        // Inline callback taps during captcha must NOT be treated as a wrong text answer or regenerate the image!
        if up.kind == UpdateKind::Callback {
            if has_new_pending && !expected.is_empty() {
                let updated_payload = encode_captcha_payload(&expected, carried.as_deref());
                member.step_payload = Some(updated_payload.clone());
                if let Err(e) = repo
                    .update_member_step(member.id, Some("child_captcha"), Some(&updated_payload))
                    .await
                {
                    log_db_warn("gates.preserve_captcha_pending", &e);
                }
            }
            if up.cb_prefix() == "cjoin" {
                tg.send_message(
                    "🤖 برای ادامه لطفاً کد امنیتی تصویر قبلی را تایپ و ارسال کنید.",
                    None,
                    None,
                    None,
                )
                .await;
            }
            return GateOutcome::Blocked;
        }

        let answer = normalize_digits(&up.text).trim().to_uppercase();
        if !expected.is_empty() && answer == expected {
            member.captcha_verified_at = Some(Utc::now());
            member.step = None;
            member.step_payload = None;
            if let Err(e) = repo.update_member_state(member).await {
                log_db_warn("gates.captcha_verified", &e);
            }
            tg.send_message("✅ کد امنیتی تایید شد!", None, None, None)
                .await;

            if bot.setting_bool("phone_lock_enabled", false) && member.phone_verified_at.is_none() {
                member.step = Some("child_phone".to_string());
                member.step_payload = carried.clone();
                if let Err(e) = repo
                    .update_member_step(member.id, Some("child_phone"), carried.as_deref())
                    .await
                {
                    log_db_warn("gates.set_phone_step", &e);
                }
                prompt_phone_verification(tg, bot, up.chat_id).await;
                return GateOutcome::Blocked;
            }
            return GateOutcome::Verified(carried);
        }

        let fresh = generate_captcha_code(5);
        let payload = encode_captcha_payload(&fresh, carried.as_deref());
        member.step = Some("child_captcha".to_string());
        member.step_payload = Some(payload.clone());
        if let Err(e) = repo
            .update_member_step(member.id, Some("child_captcha"), Some(&payload))
            .await
        {
            log_db_warn("gates.retry_captcha", &e);
        }
        let png = render_captcha_png(&fresh, captcha_style(bot));
        tg.send_photo_bytes(
            up.chat_id,
            png,
            "captcha.png",
            Some("❌ کد امنیتی اشتباه بود! لطفاً حروف تصویر جدید را ارسال کنید:"),
            None,
        )
        .await;
        return GateOutcome::Blocked;
    }

    if member.step.as_deref() == Some("child_phone") {
        let has_new_pending = clean_pending.is_some();
        let carried = clean_pending.or_else(|| {
            member
                .step_payload
                .as_deref()
                .map(str::trim)
                .filter(|s| !s.is_empty())
                .map(ToString::to_string)
        });

        if up.kind == UpdateKind::Callback {
            if has_new_pending {
                member.step_payload = carried.clone();
                if let Err(e) = repo
                    .update_member_step(member.id, Some("child_phone"), carried.as_deref())
                    .await
                {
                    log_db_warn("gates.preserve_phone_pending", &e);
                }
            }
            if up.cb_prefix() == "cjoin" {
                prompt_phone_verification(tg, bot, up.chat_id).await;
            }
            return GateOutcome::Blocked;
        }

        if let Some(contact) = &up.contact {
            // SECURITY: Require `contact.user_id == Some(up.from_id)` so manually shared non-Telegram contacts cannot spoof ownership!
            if contact.user_id != Some(up.from_id) {
                tg.send_message(
                    "❌ لطفاً فقط شماره تماس متعلق به اکانت تلگرام خودتان را از طریق دکمه زیر ارسال کنید.",
                    None,
                    None,
                    None,
                )
                .await;
                return GateOutcome::Blocked;
            }
            let raw_phone: String = contact
                .phone_number
                .chars()
                .filter(|c| c.is_ascii_digit() || *c == '+')
                .collect();
            static IRAN_RE: OnceLock<Regex> = OnceLock::new();
            let iran_re = IRAN_RE.get_or_init(|| Regex::new(r"^(\+?98|0)9\d{9}$").unwrap());
            if bot.setting_bool("phone_iran_only", false) && !iran_re.is_match(&raw_phone) {
                tg.send_message(
                    "⛔ فقط شماره‌های موبایل ایران (+98) مجاز به استفاده از این ربات هستند.",
                    None,
                    None,
                    None,
                )
                .await;
                return GateOutcome::Blocked;
            }
            member.phone = Some(raw_phone);
            member.phone_verified_at = Some(Utc::now());
            member.step = None;
            member.step_payload = None;
            if let Err(e) = repo.update_member_state(member).await {
                log_db_warn("gates.phone_verified", &e);
            }
            tg.send_message("✅ شماره تماس شما با موفقیت تایید شد!", None, None, None)
                .await;
            return GateOutcome::Verified(carried);
        }
        prompt_phone_verification(tg, bot, up.chat_id).await;
        return GateOutcome::Blocked;
    }

    if bot.setting_bool("captcha_enabled", false) && member.captcha_verified_at.is_none() {
        let code = generate_captcha_code(5);
        let payload = encode_captcha_payload(&code, clean_pending.as_deref());
        member.step = Some("child_captcha".to_string());
        member.step_payload = Some(payload.clone());
        if let Err(e) = repo
            .update_member_step(member.id, Some("child_captcha"), Some(&payload))
            .await
        {
            log_db_warn("gates.init_captcha", &e);
        }
        let png = render_captcha_png(&code, captcha_style(bot));
        let prompt = bot
            .setting_str("captcha_prompt")
            .filter(|s| !s.trim().is_empty())
            .map(escape_html)
            .unwrap_or_else(|| {
                "🤖 برای اثبات ربات نبودن، کد داخل تصویر را تایپ و ارسال کنید:".to_string()
            });
        tg.send_photo_bytes(up.chat_id, png, "captcha.png", Some(&prompt), None)
            .await;
        return GateOutcome::Blocked;
    }

    if bot.setting_bool("phone_lock_enabled", false) && member.phone_verified_at.is_none() {
        member.step = Some("child_phone".to_string());
        member.step_payload = clean_pending.clone();
        if let Err(e) = repo
            .update_member_step(member.id, Some("child_phone"), clean_pending.as_deref())
            .await
        {
            log_db_warn("gates.init_phone", &e);
        }
        prompt_phone_verification(tg, bot, up.chat_id).await;
        return GateOutcome::Blocked;
    }

    GateOutcome::Passed
}

pub async fn prompt_phone_verification(tg: &TelegramApi, bot: &ManagedBot, chat_id: i64) {
    let prompt = bot
        .setting_str("phone_prompt")
        .filter(|s| !s.trim().is_empty())
        .map(escape_html)
        .unwrap_or_else(|| {
            "📱 برای استفاده از این ربات، لطفاً شماره تماس خود را با دکمه زیر تایید کنید:"
                .to_string()
        });
    let kb = Keyboards::reply(vec![vec![json!({
        "text": "📱 ارسال شماره تماس",
        "request_contact": true,
    })]]);
    tg.send_message(&prompt, Some(&kb), None, Some(chat_id))
        .await;
}
