pub mod http;
pub mod sandbox;

use std::sync::Arc;

use async_trait::async_trait;
use haji_domain::text::truncate_html_safe;
use serde::{Deserialize, Serialize};
use serde_json::{json, Map, Value};

use crate::cache::EngineCache;

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct TelegramResponse {
    pub ok: bool,
    pub result: Option<Value>,
    pub error_code: Option<i64>,
    pub description: Option<String>,
    pub retry_after: u64,
    pub http_status: u16,
}

impl TelegramResponse {
    pub fn network_error(msg: impl Into<String>) -> Self {
        Self {
            ok: false,
            result: None,
            error_code: None,
            description: Some(msg.into()),
            retry_after: 0,
            http_status: 0,
        }
    }

    pub fn message_id(&self) -> Option<i64> {
        self.result
            .as_ref()
            .and_then(|r| r.get("message_id"))
            .and_then(Value::as_i64)
    }

    pub fn extract_uploaded_file_id(&self, field: &str) -> Option<String> {
        if !self.ok {
            return None;
        }
        let msg = self.result.as_ref()?;
        if field == "photo" {
            if let Some(arr) = msg.get("photo").and_then(Value::as_array) {
                return arr
                    .last()
                    .and_then(|p| p.get("file_id"))
                    .and_then(Value::as_str)
                    .map(ToString::to_string);
            }
        }
        msg.get(field)
            .and_then(|v| v.get("file_id"))
            .and_then(Value::as_str)
            .or_else(|| {
                msg.get("document")
                    .and_then(|v| v.get("file_id"))
                    .and_then(Value::as_str)
            })
            .map(ToString::to_string)
    }
}

#[derive(Debug, Clone, Serialize, Deserialize)]
pub struct InterceptedCall {
    pub method: String,
    pub params: Map<String, Value>,
    pub response: Option<Value>,
    pub sandbox: bool,
}

#[async_trait]
pub trait TelegramTransport: Send + Sync {
    async fn call(&self, token: &str, method: &str, params: Map<String, Value>)
        -> TelegramResponse;

    async fn send_multipart(
        &self,
        token: &str,
        method: &str,
        params: Map<String, Value>,
        file_field: &str,
        filename: &str,
        bytes: Vec<u8>,
    ) -> TelegramResponse;

    fn is_sandbox(&self) -> bool {
        false
    }
}

/// High-level Telegram Bot API client scoped to a specific bot token & default chat/callback.
#[derive(Clone)]
pub struct TelegramApi {
    transport: Arc<dyn TelegramTransport>,
    cache: Arc<EngineCache>,
    token: String,
    default_chat_id: Option<i64>,
    default_callback_id: Option<String>,
    configured_username: String,
}

impl TelegramApi {
    pub fn new(
        transport: Arc<dyn TelegramTransport>,
        cache: Arc<EngineCache>,
        token: impl Into<String>,
        configured_username: impl Into<String>,
    ) -> Self {
        Self {
            transport,
            cache,
            token: token.into(),
            default_chat_id: None,
            default_callback_id: None,
            configured_username: configured_username.into(),
        }
    }

    pub fn with_defaults(mut self, chat_id: i64, callback_id: Option<String>) -> Self {
        self.default_chat_id = if chat_id != 0 { Some(chat_id) } else { None };
        self.default_callback_id = callback_id;
        self
    }

    pub fn is_sandbox(&self) -> bool {
        self.transport.is_sandbox()
    }

    pub fn token(&self) -> &str {
        &self.token
    }

    pub fn configured_username(&self) -> &str {
        &self.configured_username
    }

    pub async fn call(&self, method: &str, params: Map<String, Value>) -> TelegramResponse {
        self.transport.call(&self.token, method, params).await
    }

    pub async fn send_message(
        &self,
        text: &str,
        reply_markup: Option<&str>,
        reply_to_message_id: Option<i64>,
        chat_id: Option<i64>,
    ) -> TelegramResponse {
        let Some(target) = chat_id.or(self.default_chat_id) else {
            return TelegramResponse::network_error("missing chat_id");
        };
        let safe = truncate_html_safe(text, 4090);
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(target));
        params.insert("text".into(), json!(safe));
        params.insert("parse_mode".into(), json!("HTML"));
        params.insert("disable_web_page_preview".into(), json!("true"));
        if let Some(rm) = reply_markup {
            params.insert("reply_markup".into(), json!(rm));
        }
        if let Some(rid) = reply_to_message_id {
            params.insert("reply_to_message_id".into(), json!(rid));
        }
        self.call("sendMessage", params).await
    }

    /// Send plain text without `parse_mode` (safe for arbitrary user/broadcast messages containing `<` or `&`).
    pub async fn send_message_plain(
        &self,
        text: &str,
        reply_markup: Option<&str>,
        chat_id: Option<i64>,
    ) -> TelegramResponse {
        let Some(target) = chat_id.or(self.default_chat_id) else {
            return TelegramResponse::network_error("missing chat_id");
        };
        let safe: String = text.chars().take(4090).collect();
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(target));
        params.insert("text".into(), json!(safe));
        params.insert("disable_web_page_preview".into(), json!("true"));
        if let Some(rm) = reply_markup {
            params.insert("reply_markup".into(), json!(rm));
        }
        self.call("sendMessage", params).await
    }

    pub async fn edit_message_text(
        &self,
        message_id: i64,
        text: &str,
        reply_markup: Option<&str>,
        chat_id: Option<i64>,
    ) -> TelegramResponse {
        let Some(target) = chat_id.or(self.default_chat_id) else {
            return TelegramResponse::network_error("missing chat_id");
        };
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(target));
        params.insert("message_id".into(), json!(message_id));
        params.insert("text".into(), json!(truncate_html_safe(text, 4090)));
        params.insert("parse_mode".into(), json!("HTML"));
        params.insert("disable_web_page_preview".into(), json!("true"));
        if let Some(rm) = reply_markup {
            params.insert("reply_markup".into(), json!(rm));
        }
        self.call("editMessageText", params).await
    }

    pub async fn edit_reply_markup(
        &self,
        message_id: i64,
        reply_markup: Option<&str>,
        chat_id: Option<i64>,
    ) -> TelegramResponse {
        let Some(target) = chat_id.or(self.default_chat_id) else {
            return TelegramResponse::network_error("missing chat_id");
        };
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(target));
        params.insert("message_id".into(), json!(message_id));
        if let Some(rm) = reply_markup {
            params.insert("reply_markup".into(), json!(rm));
        }
        self.call("editMessageReplyMarkup", params).await
    }

    pub async fn delete_message(&self, message_id: i64, chat_id: Option<i64>) -> TelegramResponse {
        let Some(target) = chat_id.or(self.default_chat_id) else {
            return TelegramResponse::network_error("missing chat_id");
        };
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(target));
        params.insert("message_id".into(), json!(message_id));
        self.call("deleteMessage", params).await
    }

    pub async fn answer_callback_query(
        &self,
        text: Option<&str>,
        show_alert: bool,
        callback_id: Option<&str>,
    ) -> TelegramResponse {
        let Some(id) = callback_id.or(self.default_callback_id.as_deref()) else {
            return TelegramResponse::network_error("missing callback_id");
        };
        let mut params = Map::new();
        params.insert("callback_query_id".into(), json!(id));
        if let Some(t) = text {
            let safe: String = t.chars().take(198).collect();
            params.insert("text".into(), json!(safe));
        }
        if show_alert {
            params.insert("show_alert".into(), json!("true"));
        }
        self.call("answerCallbackQuery", params).await
    }

    pub async fn answer_inline_query(
        &self,
        query_id: &str,
        results: &Value,
        is_personal: bool,
        extra: Map<String, Value>,
    ) -> TelegramResponse {
        let mut params = extra;
        params.insert("inline_query_id".into(), json!(query_id));
        params.insert("results".into(), json!(results.to_string()));
        params.insert(
            "is_personal".into(),
            json!(if is_personal { "true" } else { "false" }),
        );
        self.call("answerInlineQuery", params).await
    }

    pub async fn send_media(
        &self,
        item_type: &str,
        params: Map<String, Value>,
    ) -> TelegramResponse {
        let method = match item_type {
            "photo" => "sendPhoto",
            "video" => "sendVideo",
            "animation" => "sendAnimation",
            "voice" => "sendVoice",
            "audio" => "sendAudio",
            "sticker" => "sendSticker",
            "video_note" => "sendVideoNote",
            _ => "sendDocument",
        };
        self.call(method, params).await
    }

    pub async fn send_media_group(&self, media: &Value, chat_id: i64) -> TelegramResponse {
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(chat_id));
        params.insert("media".into(), json!(media.to_string()));
        self.call("sendMediaGroup", params).await
    }

    pub async fn copy_message(
        &self,
        to_chat: i64,
        from_chat: i64,
        message_id: i64,
    ) -> TelegramResponse {
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(to_chat));
        params.insert("from_chat_id".into(), json!(from_chat));
        params.insert("message_id".into(), json!(message_id));
        self.call("copyMessage", params).await
    }

    pub async fn forward_message(
        &self,
        to_chat: i64,
        from_chat: i64,
        message_id: i64,
    ) -> TelegramResponse {
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(to_chat));
        params.insert("from_chat_id".into(), json!(from_chat));
        params.insert("message_id".into(), json!(message_id));
        self.call("forwardMessage", params).await
    }

    pub async fn send_photo_bytes(
        &self,
        chat_id: i64,
        bytes: Vec<u8>,
        filename: &str,
        caption: Option<&str>,
        reply_markup: Option<&str>,
    ) -> TelegramResponse {
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(chat_id));
        if let Some(c) = caption {
            if !c.is_empty() {
                params.insert("caption".into(), json!(truncate_html_safe(c, 1020)));
                params.insert("parse_mode".into(), json!("HTML"));
            }
        }
        if let Some(rm) = reply_markup {
            params.insert("reply_markup".into(), json!(rm));
        }
        self.transport
            .send_multipart(&self.token, "sendPhoto", params, "photo", filename, bytes)
            .await
    }

    pub async fn send_multipart(
        &self,
        method: &str,
        params: Map<String, Value>,
        field: &str,
        filename: &str,
        bytes: Vec<u8>,
    ) -> TelegramResponse {
        self.transport
            .send_multipart(&self.token, method, params, field, filename, bytes)
            .await
    }

    pub async fn get_chat(&self, channel: &str) -> Option<Value> {
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(channel));
        let res = self.call("getChat", params).await;
        if res.ok {
            res.result
        } else {
            None
        }
    }

    pub async fn get_chat_member(&self, channel: &str, user_id: i64) -> Option<Value> {
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(channel));
        params.insert("user_id".into(), json!(user_id));
        let res = self.call("getChatMember", params).await;
        if res.ok {
            res.result
        } else {
            None
        }
    }

    pub async fn is_member_joined_cached(
        &self,
        channel: &str,
        user_id: i64,
        bypass_cache: bool,
        scope: &str,
    ) -> bool {
        if !bypass_cache
            && !self.is_sandbox()
            && self.cache.is_joined_cached(scope, channel, user_id)
        {
            return true;
        }
        let joined = self
            .get_chat_member(channel, user_id)
            .await
            .and_then(|v| {
                v.get("status")
                    .and_then(Value::as_str)
                    .map(ToString::to_string)
            })
            .map(|s| matches!(s.as_str(), "member" | "administrator" | "creator"))
            .unwrap_or(false);

        if joined && !self.is_sandbox() {
            self.cache.set_joined_cached(scope, channel, user_id, 20);
        }
        joined
    }

    pub async fn restrict_chat_member(
        &self,
        chat_id: i64,
        user_id: i64,
        can_send: bool,
        until_date: Option<i64>,
    ) -> TelegramResponse {
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(chat_id));
        params.insert("user_id".into(), json!(user_id));
        params.insert(
            "permissions".into(),
            json!(json!({
                "can_send_messages": can_send,
                "can_send_audios": can_send,
                "can_send_documents": can_send,
                "can_send_photos": can_send,
                "can_send_videos": can_send,
                "can_send_other_messages": can_send,
            })
            .to_string()),
        );
        if let Some(u) = until_date {
            params.insert("until_date".into(), json!(u));
        }
        self.call("restrictChatMember", params).await
    }

    pub async fn ban_chat_member(&self, chat_id: i64, user_id: i64) -> TelegramResponse {
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(chat_id));
        params.insert("user_id".into(), json!(user_id));
        self.call("banChatMember", params).await
    }

    pub async fn leave_chat(&self, chat_id: i64) -> TelegramResponse {
        let mut params = Map::new();
        params.insert("chat_id".into(), json!(chat_id));
        self.call("leaveChat", params).await
    }

    pub async fn get_webhook_info(&self) -> Option<Value> {
        let res = self.call("getWebhookInfo", Map::new()).await;
        if res.ok {
            res.result
        } else {
            None
        }
    }

    pub async fn set_webhook(&self, url: &str, secret_token: Option<&str>) -> TelegramResponse {
        let mut params = Map::new();
        params.insert("url".into(), json!(url));
        params.insert(
            "allowed_updates".into(),
            json!(json!([
                "message",
                "edited_message",
                "callback_query",
                "inline_query",
                "chat_member",
                "my_chat_member"
            ])
            .to_string()),
        );
        if let Some(sec) = secret_token {
            if !sec.is_empty() {
                params.insert("secret_token".into(), json!(sec));
            }
        }
        self.call("setWebhook", params).await
    }

    pub async fn delete_webhook(&self) -> TelegramResponse {
        self.call("deleteWebhook", Map::new()).await
    }

    pub async fn set_my_commands(&self, commands: &Value) -> TelegramResponse {
        let mut params = Map::new();
        params.insert("commands".into(), json!(commands.to_string()));
        self.call("setMyCommands", params).await
    }
}
