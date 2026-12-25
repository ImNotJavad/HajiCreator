use std::collections::HashMap;
use std::sync::OnceLock;

use chrono::Utc;
use haji_domain::jalali::{now_time_tehran, today_tehran};
use haji_domain::models::{BotMember, ManagedBot};
use haji_domain::telegram::TelegramUpdate;
use haji_domain::text::{escape_html, number_format, replace_case_insensitive};
use haji_infra::db::Repository;
use regex::{Captures, Regex};

pub async fn format_leaderboard(repo: &Repository, bot: &ManagedBot, metric: &str) -> String {
    let top = repo
        .top_bot_members(bot.id, metric, 10)
        .await
        .unwrap_or_default();
    if top.is_empty() {
        return "🏆 هنوز هیچ کاربری در جدول برترین‌ها ثبت نشده است.".to_string();
    }
    let safe_bot_name = escape_html(&bot.name);
    let mut lines = vec![format!("🏆 <b>برترین‌های {safe_bot_name}:</b>")];
    for (idx, m) in top.iter().enumerate() {
        let rank = idx + 1;
        let val = if metric == "score" { m.score } else { m.coins };
        let name = if m.name.is_empty() {
            "کاربر"
        } else {
            &m.name
        };
        lines.push(format!(
            "{rank}. {} — <code>{}</code>",
            escape_html(name),
            number_format(val)
        ));
    }
    lines.join("\n")
}

/// Single-pass template substitution so user-controlled values (`{NAME}`, `{WALLET}`) can NEVER trigger
/// second-order template injection into `{GETDB_*}` or `{TOP}`.
pub async fn fill_child_text(
    repo: &Repository,
    site_url: &str,
    bot: &ManagedBot,
    member: &BotMember,
    up: &TelegramUpdate,
    template: &str,
) -> String {
    static TOKEN_RE: OnceLock<Regex> = OnceLock::new();
    let token_re = TOKEN_RE.get_or_init(|| Regex::new(r"\{([A-Z0-9_]{2,72})\}").unwrap());

    let now = Utc::now();
    let raw_name = if !member.name.is_empty() {
        member.name.as_str()
    } else if !up.first_name.is_empty() {
        up.first_name.as_str()
    } else {
        "کاربر"
    };
    let wallet = member
        .wallet_address
        .as_deref()
        .filter(|w| !w.is_empty())
        .unwrap_or("ثبت نشده");

    // Pre-resolve dynamic tokens referenced ONLY in the original template string
    let mut kv_values: HashMap<String, String> = HashMap::new();
    let mut top_value: Option<String> = None;

    for cap in token_re.captures_iter(template) {
        let tok = &cap[1];
        if let Some(key) = tok.strip_prefix("GETDB_") {
            if !key.is_empty() && !kv_values.contains_key(key) {
                let val = match repo.lookup_kv_entry(bot.id, member.id, key).await {
                    Ok(Some(entry)) => match entry.value.as_deref() {
                        Some(v) if !v.is_empty() => escape_html(v),
                        _ => entry.numeric_value.to_string(),
                    },
                    _ => "0".to_string(),
                };
                kv_values.insert(key.to_string(), val);
            }
        } else if tok == "TOP" && top_value.is_none() {
            top_value = Some(format_leaderboard(repo, bot, "coins").await);
        }
    }

    let safe_name = escape_html(raw_name);
    let date_str = today_tehran(now);
    let time_str = now_time_tehran(now);
    let safe_bot_user = escape_html(&bot.username);
    let safe_bot_name = escape_html(&bot.name);
    let id_str = member.user_telegram_id.to_string();
    let coin_str = member.coins.to_string();
    let score_str = member.score.to_string();
    let safe_wallet = escape_html(wallet);
    let warns_str = member.warns_count.to_string();
    let refs_str = member.referrals_count.to_string();
    let safe_site = escape_html(site_url);

    let mut out = token_re
        .replace_all(template, |caps: &Captures| -> String {
            let tok = &caps[1];
            match tok {
                "NAME" => safe_name.clone(),
                "DATE" => date_str.clone(),
                "TIME" => time_str.clone(),
                "BOTUSER" => safe_bot_user.clone(),
                "BOTNAME" => safe_bot_name.clone(),
                "ID" => id_str.clone(),
                "COIN" => coin_str.clone(),
                "SCORE" => score_str.clone(),
                "WALLET" => safe_wallet.clone(),
                "WARNS" => warns_str.clone(),
                "REF_COUNT" => refs_str.clone(),
                "SITE_URL" => safe_site.clone(),
                "TOP" => top_value.clone().unwrap_or_default(),
                other => {
                    if let Some(key) = other.strip_prefix("GETDB_") {
                        kv_values
                            .get(key)
                            .cloned()
                            .unwrap_or_else(|| "0".to_string())
                    } else {
                        caps[0].to_string()
                    }
                }
            }
        })
        .into_owned();

    if let Ok(rules) = repo.active_text_rules_cached(bot.id, "replace").await {
        for rule in rules {
            if !rule.pattern.is_empty() {
                out = replace_case_insensitive(
                    &out,
                    &rule.pattern,
                    rule.replacement.as_deref().unwrap_or(""),
                );
            }
        }
    }

    out
}
