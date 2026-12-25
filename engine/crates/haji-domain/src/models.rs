use chrono::{DateTime, Utc};
use serde::{Deserialize, Serialize};
use serde_json::Value;

/// Weighted wheel prize configuration matching `CoinEconomyService::WHEEL_PRIZES`.
#[derive(Debug, Clone, Copy)]
pub struct WheelPrize {
    pub label: &'static str,
    pub reward: i64,
    pub weight: u32,
}

pub const WHEEL_PRIZES: &[WheelPrize] = &[
    WheelPrize {
        label: "۰ سکه (پوچ 😅)",
        reward: 0,
        weight: 42,
    },
    WheelPrize {
        label: "+۱۰ سکه ✨",
        reward: 10,
        weight: 28,
    },
    WheelPrize {
        label: "+۲۰ سکه 🎉",
        reward: 20,
        weight: 17,
    },
    WheelPrize {
        label: "+۳۵ سکه 🔥",
        reward: 35,
        weight: 9,
    },
    WheelPrize {
        label: "+۷۵ سکه 💎",
        reward: 75,
        weight: 3,
    },
    WheelPrize {
        label: "+۱۵۰ سکه جک‌پات 👑",
        reward: 150,
        weight: 1,
    },
];

pub fn pick_weighted_prize(rng: &mut impl rand::Rng) -> &'static WheelPrize {
    let total: u32 = WHEEL_PRIZES.iter().map(|p| p.weight).sum();
    let roll = rng.gen_range(1..=total);
    let mut acc = 0;
    for prize in WHEEL_PRIZES {
        acc += prize.weight;
        if roll <= acc {
            return prize;
        }
    }
    &WHEEL_PRIZES[0]
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct User {
    pub id: i64,
    pub telegram_id: Option<i64>,
    pub name: String,
    pub telegram_username: Option<String>,
    pub role: String,
    pub permissions: Option<Value>,
    pub step: Option<String>,
    pub step_payload: Option<String>,
    pub is_banned: bool,
    pub ban_until: Option<DateTime<Utc>>,
    pub flood_until: Option<DateTime<Utc>>,
    pub violations: i64,
    pub coins: i64,
    pub joined_jalali: Option<String>,
}

impl User {
    pub fn is_owner(&self) -> bool {
        self.role == "owner"
    }

    pub fn is_admin(&self) -> bool {
        self.role == "owner" || self.role == "admin"
    }

    pub fn has_permission(&self, perm: &str) -> bool {
        if self.is_owner() {
            return true;
        }
        if !self.is_admin() {
            return false;
        }
        if matches!(perm, "admins" | "bot_power") {
            return false;
        }
        match &self.permissions {
            None => true,
            Some(Value::Null) => true,
            Some(Value::Array(arr)) => arr.iter().any(|v| v.as_str() == Some(perm)),
            Some(Value::Object(map)) => map.get(perm).and_then(Value::as_bool).unwrap_or(false),
            _ => false,
        }
    }

    pub fn is_temp_banned(&self, now: DateTime<Utc>) -> bool {
        self.ban_until.map(|until| until > now).unwrap_or(false)
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ManagedBot {
    pub id: i64,
    pub uuid: String,
    pub owner_id: i64,
    pub owner_telegram_id: Option<i64>,
    pub name: String,
    pub username: String,
    /// Raw column value (may be Laravel-encrypted payload or plaintext in tests).
    pub bot_token_raw: Option<String>,
    /// Decrypted token ready for Bot API calls.
    pub bot_token: Option<String>,
    pub webhook_secret: String,
    pub template_slug: String,
    pub is_active: bool,
    pub is_sandbox: bool,
    pub welcome_text: Option<String>,
    pub fallback_text: Option<String>,
    pub settings: Value,
    pub members_count: i64,
    pub last_update_at: Option<DateTime<Utc>>,
}

impl ManagedBot {
    pub fn setting_bool(&self, key: &str, default: bool) -> bool {
        match self.settings.get(key) {
            Some(Value::Bool(b)) => *b,
            Some(Value::Number(n)) => n.as_i64().unwrap_or(0) != 0,
            Some(Value::String(s)) => {
                matches!(s.to_lowercase().as_str(), "1" | "true" | "on" | "yes")
            }
            _ => default,
        }
    }

    pub fn setting_i64(&self, key: &str, default: i64) -> i64 {
        match self.settings.get(key) {
            Some(Value::Number(n)) => n.as_i64().unwrap_or(default),
            Some(Value::String(s)) => s.trim().parse().unwrap_or(default),
            _ => default,
        }
    }

    pub fn setting_str(&self, key: &str) -> Option<&str> {
        self.settings.get(key).and_then(Value::as_str)
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct BotNode {
    pub id: i64,
    pub bot_id: i64,
    pub parent_id: Option<i64>,
    pub title: String,
    pub node_type: String,
    pub display_mode: String,
    pub trigger_value: Option<String>,
    pub response_text: Option<String>,
    pub bundle_id: Option<i64>,
    pub url: Option<String>,
    pub payload_json: Option<Value>,
    pub required_channel: Option<String>,
    pub coin_cost: i64,
    pub max_clicks: Option<i64>,
    pub clicks_count: i64,
    pub expires_at: Option<DateTime<Utc>>,
    pub lock_code: Option<String>,
    pub auto_edit: bool,
    pub row_order: i64,
    pub col_order: i64,
    pub is_active: bool,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct BotMember {
    pub id: i64,
    pub bot_id: i64,
    pub user_telegram_id: i64,
    pub user_id: Option<i64>,
    pub name: String,
    pub username: Option<String>,
    pub phone: Option<String>,
    pub phone_verified_at: Option<DateTime<Utc>>,
    pub captcha_verified_at: Option<DateTime<Utc>>,
    pub wallet_address: Option<String>,
    pub role: String,
    pub step: Option<String>,
    pub step_payload: Option<String>,
    pub current_menu_id: Option<i64>,
    pub coins: i64,
    pub score: i64,
    pub referrals_count: i64,
    pub referred_by_tg_id: Option<i64>,
    pub is_banned: bool,
    pub violations: i64,
    pub warns_count: i64,
    pub muted_until: Option<DateTime<Utc>>,
    pub flood_until: Option<DateTime<Utc>>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct LockChannel {
    pub id: i64,
    pub bot_id: Option<i64>,
    pub channel_identifier: String,
    pub title: Option<String>,
    pub invite_link: Option<String>,
    pub kind: String,
    pub is_active: bool,
    pub expires_at: Option<DateTime<Utc>>,
}

impl LockChannel {
    pub fn is_numeric_id(&self) -> bool {
        let s = self.channel_identifier.trim();
        let digits = s.strip_prefix('-').unwrap_or(s);
        !digits.is_empty() && digits.chars().all(|c| c.is_ascii_digit())
    }

    pub fn normalized_telegram_id(&self) -> String {
        let s = self.channel_identifier.trim();
        if s.starts_with('@') || s.starts_with("-100") {
            s.to_string()
        } else if s.starts_with('-') && self.is_numeric_id() {
            // Preserve valid negative group chat IDs as-is; supergroup/channel IDs already start with -100
            s.to_string()
        } else if self.is_numeric_id() {
            format!("-100{s}")
        } else {
            format!("@{s}")
        }
    }

    pub fn public_url(&self) -> Option<String> {
        if let Some(link) = &self.invite_link {
            let trimmed = link.trim();
            let low = trimmed.to_ascii_lowercase();
            if low.starts_with("https://") || low.starts_with("http://") || low.starts_with("tg://")
            {
                return Some(trimmed.to_string());
            }
        }
        let s = self.channel_identifier.trim();
        if let Some(clean) = s.strip_prefix('@') {
            if !clean.is_empty() {
                return Some(format!("https://t.me/{clean}"));
            }
        } else if !self.is_numeric_id()
            && !s.is_empty()
            && s.chars().all(|c| c.is_ascii_alphanumeric() || c == '_')
        {
            return Some(format!("https://t.me/{s}"));
        }
        None
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct BotTextRule {
    pub id: i64,
    pub bot_id: i64,
    pub rule_type: String,
    pub pattern: String,
    pub replacement: Option<String>,
    pub is_active: bool,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct BotKvEntry {
    pub id: i64,
    pub bot_id: i64,
    pub scope: String,
    pub key: String,
    pub bot_member_id: Option<i64>,
    pub value: Option<String>,
    pub numeric_value: i64,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct MediaBundle {
    pub id: i64,
    pub code: String,
    pub title: Option<String>,
    pub caption: Option<String>,
    pub password: Option<String>,
    pub max_downloads: i64,
    pub downloads_count: i64,
    pub likes_count: i64,
    pub dislikes_count: i64,
    pub is_public: bool,
    pub is_active: bool,
    pub bot_id: Option<i64>,
}

impl MediaBundle {
    pub fn has_password(&self) -> bool {
        self.password
            .as_deref()
            .map(|p| !p.is_empty())
            .unwrap_or(false)
    }

    pub fn is_limit_reached(&self) -> bool {
        self.max_downloads > 0 && self.downloads_count >= self.max_downloads
    }

    pub fn display_title(&self) -> String {
        if let Some(t) = &self.title {
            let trimmed = t.trim();
            if !trimmed.is_empty() {
                return trimmed.to_string();
            }
        }
        format!("بسته رسانه {}", self.code)
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct MediaItem {
    pub id: i64,
    pub bundle_id: i64,
    pub source: String,
    pub item_type: String,
    pub telegram_file_id: Option<String>,
    pub telegram_thumb_id: Option<String>,
    pub storage_disk: Option<String>,
    pub storage_path: Option<String>,
    pub original_name: Option<String>,
    pub mime_type: Option<String>,
    pub file_size_bytes: i64,
    pub sort_order: i64,
}

impl MediaItem {
    pub fn type_fa(&self) -> &'static str {
        match self.item_type.as_str() {
            "photo" => "تصویر",
            "video" => "ویدیو",
            "audio" => "صوت",
            "voice" => "ویس",
            "animation" => "گیف",
            "sticker" => "استیکر",
            "video_note" => "ویدیو نوت",
            _ => "فایل",
        }
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct AdBanner {
    pub id: i64,
    pub kind: String,
    pub telegram_chat_id: Option<i64>,
    pub telegram_message_id: Option<i64>,
    pub title: Option<String>,
    pub text: Option<String>,
    pub target_url: Option<String>,
    pub position: String,
    pub is_active: bool,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct BotFlow {
    pub id: i64,
    pub name: String,
    pub trigger_type: String,
    pub trigger_value: String,
    pub response_text: String,
    pub inline_buttons: Option<Value>,
    pub show_in_main_menu: bool,
    pub show_in_bot_commands: bool,
    pub sort_order: i64,
    pub is_active: bool,
}

impl BotFlow {
    pub fn normalized_command(&self) -> String {
        self.trigger_value
            .trim()
            .trim_start_matches('/')
            .to_lowercase()
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct Broadcast {
    pub id: i64,
    pub created_by: Option<i64>,
    pub mode: String,
    pub message_text: Option<String>,
    pub from_chat_id: Option<i64>,
    pub telegram_message_id: Option<i64>,
    pub target_filter: String,
    pub status: String,
    pub last_user_id: i64,
    pub total_targets: i64,
    pub ok_count: i64,
    pub fail_count: i64,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct BotBroadcast {
    pub id: i64,
    pub bot_id: i64,
    pub audience: String,
    pub message_text: String,
    pub button_text: Option<String>,
    pub button_url: Option<String>,
    pub total_targets: i64,
    pub last_member_id: i64,
    pub ok_count: i64,
    pub fail_count: i64,
    pub status: String,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ScheduledDeletion {
    pub id: i64,
    pub bot_id: Option<i64>,
    pub chat_id: i64,
    pub message_id: i64,
    pub action: String,
    pub due_at: DateTime<Utc>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct BotMemberStats {
    pub mem_count: i64,
    pub total_coins: i64,
    pub total_refs: i64,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct SummaryCounts {
    pub users: i64,
    pub bundles: i64,
    pub downloads: i64,
    pub open_tickets: i64,
    pub active_bots: i64,
}
