use std::sync::OnceLock;

use chrono::{Duration, Utc};
use haji_domain::models::{BotMember, ManagedBot};
use haji_domain::telegram::TelegramUpdate;
use haji_domain::text::{case_insensitive_contains, escape_html};
use haji_infra::db::pool::log_db_warn;
use haji_infra::db::Repository;
use haji_infra::telegram::TelegramApi;
use regex::Regex;
use serde_json::Value;

pub async fn handle_group_message(
    repo: &Repository,
    tg: &TelegramApi,
    bot: &ManagedBot,
    member: &mut BotMember,
    up: &TelegramUpdate,
) -> bool {
    if !matches!(up.chat_type.as_str(), "group" | "supergroup") {
        return false;
    }

    if bot.setting_bool("leave_groups", false) {
        let farewell = bot
            .setting_str("group_leave_text")
            .unwrap_or("👋 ربات مجاز به فعالیت در این گروه نیست و خارج می‌شود.")
            .trim();
        if !farewell.is_empty() {
            tg.send_message(farewell, None, None, Some(up.chat_id))
                .await;
        }
        tg.leave_chat(up.chat_id).await;
        return true;
    }

    if !up.new_chat_members.is_empty() {
        let welcome_tpl = bot.setting_str("group_welcome_text").unwrap_or("").trim();
        if !welcome_tpl.is_empty() && bot.setting_bool("group_welcome_enabled", false) {
            for joined in &up.new_chat_members {
                let name = escape_html(if joined.first_name.is_empty() {
                    "دوست عزیز"
                } else {
                    &joined.first_name
                });
                let res = tg
                    .send_message(
                        &welcome_tpl.replace("{NAME}", &name),
                        None,
                        None,
                        Some(up.chat_id),
                    )
                    .await;
                maybe_schedule_group_delete(repo, bot, up.chat_id, res.message_id()).await;
            }
        }
        return true;
    }

    if up.left_chat_member.is_some() {
        return true;
    }

    if is_group_admin(repo, tg, bot, member, up).await {
        return false;
    }

    let text = if !up.text.is_empty() {
        up.text.as_str()
    } else {
        up.caption.as_str()
    };

    let Some(violation) = detect_violation(repo, bot, text, up).await else {
        return false;
    };

    if let Some(mid) = up.message_id {
        tg.delete_message(mid, Some(up.chat_id)).await;
    }

    let max_warns = bot.setting_i64("max_warns", 3).clamp(1, 20);
    let action = bot.setting_str("warn_action").unwrap_or("mute");
    let safe_name = escape_html(if member.name.is_empty() {
        "کاربر"
    } else {
        &member.name
    });

    let next_warns = repo
        .update_member_moderation(member.id, 1, 1, None, None)
        .await
        .unwrap_or(member.warns_count + 1);
    member.warns_count = next_warns;
    member.violations += 1;

    if member.warns_count >= max_warns {
        let mute_hours = bot.setting_i64("warn_mute_hours", 24).max(1);
        let (msg_text, enforced) = if action == "ban" {
            let res = tg.ban_chat_member(up.chat_id, up.from_id).await;
            let tpl = bot
                .setting_str("max_warn_text")
                .map(ToString::to_string)
                .unwrap_or_else(|| {
                    format!("⛔ {{NAME}} به دلیل رسیدن به سقف اخطار ({max_warns}/{max_warns}) از گروه اخراج شد.")
                });
            (tpl, res.ok)
        } else {
            let until = Utc::now() + Duration::hours(mute_hours);
            member.muted_until = Some(until);
            let res = tg
                .restrict_chat_member(up.chat_id, up.from_id, false, Some(until.timestamp()))
                .await;
            let tpl = bot
                .setting_str("max_warn_text")
                .map(ToString::to_string)
                .unwrap_or_else(|| {
                    format!("🔇 {{NAME}} به دلیل رسیدن به سقف اخطار به مدت {mute_hours} ساعت در گروه سکوت شد.")
                });
            (tpl, res.ok)
        };
        if enforced {
            if let Err(e) = repo
                .update_member_moderation(
                    member.id,
                    -member.warns_count,
                    0,
                    member.muted_until,
                    None,
                )
                .await
            {
                log_db_warn("moderation.reset_warns", &e);
            }
            member.warns_count = 0;
            let rendered = msg_text
                .replace("{NAME}", &safe_name)
                .replace("{REASON}", violation);
            let res = tg
                .send_message(&rendered, None, None, Some(up.chat_id))
                .await;
            maybe_schedule_group_delete(repo, bot, up.chat_id, res.message_id()).await;
        }
        return true;
    }

    let warn_tpl = bot
        .setting_str("warn_text")
        .unwrap_or("⚠️ {NAME}، ارسال {REASON} در این گروه مجاز نیست! (اخطار {WARN} از {MAX})");
    let rendered = warn_tpl
        .replace("{NAME}", &safe_name)
        .replace("{REASON}", violation)
        .replace("{WARN}", &member.warns_count.to_string())
        .replace("{MAX}", &max_warns.to_string());
    let res = tg
        .send_message(&rendered, None, None, Some(up.chat_id))
        .await;
    maybe_schedule_group_delete(repo, bot, up.chat_id, res.message_id()).await;
    true
}

fn has_link_entity(up: &TelegramUpdate) -> bool {
    let msg = up
        .raw
        .get("message")
        .or_else(|| up.raw.get("edited_message"));
    let Some(m) = msg else { return false };
    for field in ["entities", "caption_entities"] {
        if let Some(arr) = m.get(field).and_then(Value::as_array) {
            for ent in arr {
                if let Some(t) = ent.get("type").and_then(Value::as_str) {
                    if matches!(t, "url" | "text_link") {
                        return true;
                    }
                }
            }
        }
    }
    false
}

async fn detect_violation(
    repo: &Repository,
    bot: &ManagedBot,
    text: &str,
    up: &TelegramUpdate,
) -> Option<&'static str> {
    if bot.setting_bool("anti_forward", false) && up.is_forward {
        return Some("پیام فورواردشده");
    }

    static LINK_RE: OnceLock<Regex> = OnceLock::new();
    let link_re = LINK_RE.get_or_init(|| {
        Regex::new(r"(?i)(https?://|t\.me/|telegram\.me/|telegram\.dog/|\b[a-z0-9-]{2,}\.(com|ir|org|net|io|me|co|xyz|app|dev)\b)")
            .unwrap()
    });
    if bot.setting_bool("anti_link", false)
        && (has_link_entity(up) || (!text.is_empty() && link_re.is_match(text)))
    {
        return Some("لینک");
    }

    static USER_RE: OnceLock<Regex> = OnceLock::new();
    let user_re = USER_RE.get_or_init(|| Regex::new(r"@[A-Za-z0-9_]{3,}").unwrap());
    if bot.setting_bool("anti_username", false) && !text.is_empty() && user_re.is_match(text) {
        return Some("آیدی/یوزرنیم");
    }

    if !text.is_empty() && bot.setting_bool("word_filter_enabled", true) {
        if let Ok(rules) = repo.active_text_rules_cached(bot.id, "filter").await {
            for rule in rules {
                if !rule.pattern.is_empty() && case_insensitive_contains(text, &rule.pattern) {
                    return Some("کلمات غیرمجاز");
                }
            }
        }
    }

    None
}

async fn is_group_admin(
    repo: &Repository,
    tg: &TelegramApi,
    bot: &ManagedBot,
    member: &BotMember,
    up: &TelegramUpdate,
) -> bool {
    if member.role == "owner" || member.role == "admin" || bot.owner_telegram_id == Some(up.from_id)
    {
        return true;
    }
    if !tg.is_sandbox() {
        if let Some(cached) = repo.cache.get_group_admin(bot.id, up.chat_id, up.from_id) {
            return cached;
        }
    }
    // Only cache the result when Telegram API actually returned a valid member object
    if let Some(v) = tg
        .get_chat_member(&up.chat_id.to_string(), up.from_id)
        .await
    {
        let is_adm = v
            .get("status")
            .and_then(Value::as_str)
            .map(|s| matches!(s, "administrator" | "creator"))
            .unwrap_or(false);
        if !tg.is_sandbox() {
            repo.cache
                .set_group_admin(bot.id, up.chat_id, up.from_id, is_adm);
        }
        return is_adm;
    }
    false
}

async fn maybe_schedule_group_delete(
    repo: &Repository,
    bot: &ManagedBot,
    chat_id: i64,
    message_id: Option<i64>,
) {
    let seconds = bot.setting_i64("group_autodel_seconds", 0);
    if seconds > 0 {
        if let Some(mid) = message_id {
            if let Err(e) = repo
                .insert_scheduled_deletion(
                    Some(bot.id),
                    chat_id,
                    mid,
                    "delete",
                    Utc::now() + Duration::seconds(seconds),
                )
                .await
            {
                log_db_warn("moderation.schedule_delete", &e);
            }
        }
    }
}
