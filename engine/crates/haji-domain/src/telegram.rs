use serde::{Deserialize, Serialize};
use serde_json::{json, Value};

#[derive(Debug, Clone, Copy, PartialEq, Eq, Serialize, Deserialize)]
#[serde(rename_all = "snake_case")]
pub enum UpdateKind {
    Empty,
    Message,
    Callback,
    InlineQuery,
    ChatMember,
    MyChatMember,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ContactInfo {
    pub phone_number: String,
    pub user_id: Option<i64>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct ChatMemberBasic {
    pub id: i64,
    pub first_name: String,
    pub username: Option<String>,
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct TelegramUpdate {
    pub update_id: i64,
    pub kind: UpdateKind,
    pub chat_id: i64,
    pub chat_type: String,
    pub from_id: i64,
    pub first_name: String,
    pub username: Option<String>,
    pub message_id: Option<i64>,
    pub text: String,
    pub caption: String,
    pub command: String,
    pub command_target: Option<String>,
    pub command_payload: String,
    pub is_edited: bool,
    pub callback_id: Option<String>,
    pub callback_data: String,
    pub inline_message_id: Option<String>,
    pub inline_query_id: Option<String>,
    pub inline_query_text: String,
    pub old_member_status: Option<String>,
    pub new_member_status: Option<String>,
    pub is_forward: bool,
    pub contact: Option<ContactInfo>,
    pub new_chat_members: Vec<ChatMemberBasic>,
    pub left_chat_member: Option<ChatMemberBasic>,
    pub media_type: Option<String>,
    pub media_file_id: Option<String>,
    pub raw: Value,
}

impl TelegramUpdate {
    pub fn from_value(raw: Value) -> Self {
        let update_id = raw.get("update_id").and_then(Value::as_i64).unwrap_or(0);
        let mut up = Self {
            update_id,
            kind: UpdateKind::Empty,
            chat_id: 0,
            chat_type: "private".to_string(),
            from_id: 0,
            first_name: String::new(),
            username: None,
            message_id: None,
            text: String::new(),
            caption: String::new(),
            command: String::new(),
            command_target: None,
            command_payload: String::new(),
            is_edited: false,
            callback_id: None,
            callback_data: String::new(),
            inline_message_id: None,
            inline_query_id: None,
            inline_query_text: String::new(),
            old_member_status: None,
            new_member_status: None,
            is_forward: false,
            contact: None,
            new_chat_members: Vec::new(),
            left_chat_member: None,
            media_type: None,
            media_file_id: None,
            raw: Value::Null,
        };

        if let Some(cb) = raw.get("callback_query") {
            up.kind = UpdateKind::Callback;
            up.callback_id = cb
                .get("id")
                .and_then(Value::as_str)
                .map(ToString::to_string);
            up.callback_data = cb
                .get("data")
                .and_then(Value::as_str)
                .unwrap_or_default()
                .to_string();
            up.inline_message_id = cb
                .get("inline_message_id")
                .and_then(Value::as_str)
                .map(ToString::to_string);
            if let Some(from) = cb.get("from") {
                up.from_id = from.get("id").and_then(Value::as_i64).unwrap_or(0);
                up.first_name = from
                    .get("first_name")
                    .and_then(Value::as_str)
                    .unwrap_or_default()
                    .to_string();
                up.username = from
                    .get("username")
                    .and_then(Value::as_str)
                    .map(ToString::to_string);
            }
            if let Some(msg) = cb.get("message") {
                up.message_id = msg.get("message_id").and_then(Value::as_i64);
                if let Some(chat) = msg.get("chat") {
                    up.chat_id = chat.get("id").and_then(Value::as_i64).unwrap_or(up.from_id);
                    up.chat_type = chat
                        .get("type")
                        .and_then(Value::as_str)
                        .unwrap_or("private")
                        .to_string();
                }
            } else {
                up.chat_id = up.from_id;
            }
            up.raw = raw;
            return up;
        }

        if let Some(iq) = raw.get("inline_query") {
            up.kind = UpdateKind::InlineQuery;
            up.inline_query_id = iq
                .get("id")
                .and_then(Value::as_str)
                .map(ToString::to_string);
            up.inline_query_text = iq
                .get("query")
                .and_then(Value::as_str)
                .unwrap_or_default()
                .to_string();
            if let Some(from) = iq.get("from") {
                up.from_id = from.get("id").and_then(Value::as_i64).unwrap_or(0);
                up.first_name = from
                    .get("first_name")
                    .and_then(Value::as_str)
                    .unwrap_or_default()
                    .to_string();
                up.username = from
                    .get("username")
                    .and_then(Value::as_str)
                    .map(ToString::to_string);
                up.chat_id = up.from_id;
            }
            up.raw = raw;
            return up;
        }

        if let Some(cm) = raw.get("chat_member").or_else(|| raw.get("my_chat_member")) {
            up.kind = if raw.get("chat_member").is_some() {
                UpdateKind::ChatMember
            } else {
                UpdateKind::MyChatMember
            };
            if let Some(chat) = cm.get("chat") {
                up.chat_id = chat.get("id").and_then(Value::as_i64).unwrap_or(0);
                up.chat_type = chat
                    .get("type")
                    .and_then(Value::as_str)
                    .unwrap_or("channel")
                    .to_string();
            }
            up.old_member_status = cm
                .get("old_chat_member")
                .and_then(|m| m.get("status"))
                .and_then(Value::as_str)
                .map(ToString::to_string);
            up.new_member_status = cm
                .get("new_chat_member")
                .and_then(|m| m.get("status"))
                .and_then(Value::as_str)
                .map(ToString::to_string);
            if let Some(user) = cm.get("new_chat_member").and_then(|m| m.get("user")) {
                up.from_id = user.get("id").and_then(Value::as_i64).unwrap_or(0);
                up.first_name = user
                    .get("first_name")
                    .and_then(Value::as_str)
                    .unwrap_or_default()
                    .to_string();
                up.username = user
                    .get("username")
                    .and_then(Value::as_str)
                    .map(ToString::to_string);
            }
            up.raw = raw;
            return up;
        }

        let is_edited = raw.get("message").is_none() && raw.get("edited_message").is_some();
        if let Some(msg) = raw.get("message").or_else(|| raw.get("edited_message")) {
            up.kind = UpdateKind::Message;
            up.is_edited = is_edited;
            up.message_id = msg.get("message_id").and_then(Value::as_i64);
            if let Some(from) = msg.get("from") {
                up.from_id = from.get("id").and_then(Value::as_i64).unwrap_or(0);
                up.first_name = from
                    .get("first_name")
                    .and_then(Value::as_str)
                    .unwrap_or_default()
                    .to_string();
                up.username = from
                    .get("username")
                    .and_then(Value::as_str)
                    .map(ToString::to_string);
            }
            if let Some(chat) = msg.get("chat") {
                up.chat_id = chat.get("id").and_then(Value::as_i64).unwrap_or(up.from_id);
                up.chat_type = chat
                    .get("type")
                    .and_then(Value::as_str)
                    .unwrap_or("private")
                    .to_string();
            }
            up.text = msg
                .get("text")
                .and_then(Value::as_str)
                .unwrap_or_default()
                .to_string();
            up.caption = msg
                .get("caption")
                .and_then(Value::as_str)
                .unwrap_or_default()
                .to_string();

            up.is_forward = msg.get("forward_origin").is_some()
                || msg.get("forward_from").is_some()
                || msg.get("forward_from_chat").is_some()
                || msg.get("forward_date").is_some();

            if let Some(contact) = msg.get("contact") {
                if let Some(phone) = contact.get("phone_number").and_then(Value::as_str) {
                    up.contact = Some(ContactInfo {
                        phone_number: phone.to_string(),
                        user_id: contact.get("user_id").and_then(Value::as_i64),
                    });
                }
            }

            if let Some(arr) = msg.get("new_chat_members").and_then(Value::as_array) {
                for u in arr {
                    up.new_chat_members.push(ChatMemberBasic {
                        id: u.get("id").and_then(Value::as_i64).unwrap_or(0),
                        first_name: u
                            .get("first_name")
                            .and_then(Value::as_str)
                            .unwrap_or("دوست عزیز")
                            .to_string(),
                        username: u
                            .get("username")
                            .and_then(Value::as_str)
                            .map(ToString::to_string),
                    });
                }
            }
            if let Some(left) = msg.get("left_chat_member") {
                up.left_chat_member = Some(ChatMemberBasic {
                    id: left.get("id").and_then(Value::as_i64).unwrap_or(0),
                    first_name: left
                        .get("first_name")
                        .and_then(Value::as_str)
                        .unwrap_or_default()
                        .to_string(),
                    username: left
                        .get("username")
                        .and_then(Value::as_str)
                        .map(ToString::to_string),
                });
            }

            // Parse slash command: `/cmd@botname payload`
            let trimmed = up.text.trim();
            if let Some(rest) = trimmed.strip_prefix('/') {
                let mut parts = rest.splitn(2, char::is_whitespace);
                let head = parts.next().unwrap_or("");
                let (cmd_part, target_part) = match head.split_once('@') {
                    Some((c, t)) => (c, Some(t.trim().to_lowercase())),
                    None => (head, None),
                };
                let cmd_clean = cmd_part.to_lowercase();
                if !cmd_clean.is_empty()
                    && cmd_clean
                        .chars()
                        .all(|c| c.is_ascii_alphanumeric() || c == '_')
                {
                    up.command = cmd_clean;
                    up.command_target = target_part.filter(|t| !t.is_empty());
                    up.command_payload = parts.next().unwrap_or("").trim().to_string();
                }
            }

            // Extract media file_id if present (check animation before document because GIFs include both)
            if let Some(photos) = msg.get("photo").and_then(Value::as_array) {
                if let Some(fid) = photos
                    .last()
                    .and_then(|p| p.get("file_id"))
                    .and_then(Value::as_str)
                {
                    up.media_type = Some("photo".to_string());
                    up.media_file_id = Some(fid.to_string());
                }
            } else {
                for mtype in [
                    "animation",
                    "video",
                    "audio",
                    "voice",
                    "sticker",
                    "video_note",
                    "document",
                ] {
                    if let Some(fid) = msg
                        .get(mtype)
                        .and_then(|m| m.get("file_id"))
                        .and_then(Value::as_str)
                    {
                        up.media_type = Some(mtype.to_string());
                        up.media_file_id = Some(fid.to_string());
                        break;
                    }
                }
            }
        }

        up.raw = raw;
        up
    }

    pub fn is_private(&self) -> bool {
        self.chat_type == "private"
    }

    /// Returns true if command has no `@target` or targets this bot username (case-insensitive).
    pub fn is_command_for(&self, bot_username: &str) -> bool {
        match &self.command_target {
            None => true,
            Some(target) => {
                let clean = bot_username.trim().trim_start_matches('@');
                clean.is_empty() || target.eq_ignore_ascii_case(clean)
            }
        }
    }

    pub fn is_interactive(&self) -> bool {
        matches!(self.kind, UpdateKind::Message | UpdateKind::Callback)
    }

    pub fn cb_prefix(&self) -> &str {
        self.callback_data.split('|').next().unwrap_or("")
    }

    pub fn cb_arg(&self) -> &str {
        self.callback_data
            .split_once('|')
            .map(|(_, a)| a)
            .unwrap_or("")
    }
}

pub struct Keyboards;

impl Keyboards {
    pub fn reply(rows: Vec<Vec<Value>>) -> String {
        json!({
            "keyboard": rows,
            "resize_keyboard": true,
        })
        .to_string()
    }

    pub fn inline(rows: Vec<Vec<Value>>) -> String {
        json!({
            "inline_keyboard": rows,
        })
        .to_string()
    }

    pub fn back() -> String {
        Self::reply(vec![vec![json!({"text": "🔙 بازگشت"})]])
    }

    pub fn like_inline(bundle_id: i64, likes: i64, dislikes: i64) -> String {
        Self::inline(vec![vec![
            json!({"text": format!("👍 {likes}"), "callback_data": format!("like|{bundle_id}")}),
            json!({"text": format!("👎 {dislikes}"), "callback_data": format!("dislike|{bundle_id}")}),
        ]])
    }

    pub fn user_keyboard(
        top_active: bool,
        contact_active: bool,
        custom_buttons: &[String],
        top_label: &str,
        contact_label: &str,
        site_url: Option<&str>,
        site_label: &str,
    ) -> String {
        let mut rows: Vec<Vec<Value>> = Vec::new();
        if top_active {
            rows.push(vec![json!({"text": top_label})]);
        }
        let clean: Vec<&str> = custom_buttons
            .iter()
            .map(|s| s.trim())
            .filter(|s| !s.is_empty())
            .collect();
        for chunk in clean.chunks(2) {
            rows.push(chunk.iter().map(|t| json!({"text": t})).collect());
        }
        if contact_active {
            rows.push(vec![json!({"text": contact_label})]);
        }
        if let Some(u) = site_url {
            if !u.is_empty() {
                rows.push(vec![json!({"text": site_label})]);
            }
        }
        if rows.is_empty() {
            rows.push(vec![json!({"text": "🔄 منوی اصلی"})]);
        }
        Self::reply(rows)
    }
}
