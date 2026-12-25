use std::sync::atomic::{AtomicI64, Ordering};
use std::sync::{Arc, Mutex};

use async_trait::async_trait;
use serde_json::{json, Map, Value};

use super::{InterceptedCall, TelegramResponse, TelegramTransport};

/// Deterministic in-memory Telegram transport for the Studio/Admin Live Simulator & automated tests.
pub struct SandboxTelegramTransport {
    fake_member_status: String,
    bot_username: String,
    seq: AtomicI64,
    calls: Mutex<Vec<InterceptedCall>>,
}

impl SandboxTelegramTransport {
    pub fn new(fake_member_status: impl Into<String>, bot_username: impl Into<String>) -> Self {
        Self {
            fake_member_status: fake_member_status.into(),
            bot_username: bot_username.into(),
            seq: AtomicI64::new(80000),
            calls: Mutex::new(Vec::new()),
        }
    }

    pub fn take_calls(&self) -> Vec<InterceptedCall> {
        let mut guard = self.calls.lock().unwrap_or_else(|e| e.into_inner());
        std::mem::take(&mut *guard)
    }

    pub fn calls(&self) -> Vec<InterceptedCall> {
        self.calls.lock().unwrap_or_else(|e| e.into_inner()).clone()
    }

    fn mock_response(&self, method: &str, params: &Map<String, Value>) -> Value {
        let seq = self.seq.fetch_add(1, Ordering::Relaxed) + 1;
        match method {
            "getMe" => json!({
                "ok": true,
                "result": {
                    "id": 999999,
                    "is_bot": true,
                    "username": self.bot_username,
                    "first_name": "SandboxBot"
                }
            }),
            "getChatMember" => json!({
                "ok": true,
                "result": { "status": self.fake_member_status }
            }),
            "getChat" => json!({
                "ok": true,
                "result": {
                    "id": -100999888,
                    "title": "کانال شبیه‌ساز",
                    "invite_link": "https://t.me/+SandboxInvite"
                }
            }),
            "sendMediaGroup" => {
                let count = params
                    .get("media")
                    .and_then(Value::as_str)
                    .and_then(|s| serde_json::from_str::<Vec<Value>>(s).ok())
                    .map(|v| v.len().max(1))
                    .unwrap_or(2);
                let mut res = Vec::with_capacity(count);
                res.push(json!({ "message_id": seq }));
                for _ in 1..count {
                    let next = self.seq.fetch_add(1, Ordering::Relaxed) + 1;
                    res.push(json!({ "message_id": next }));
                }
                json!({ "ok": true, "result": res })
            }
            "deleteMessage"
            | "answerCallbackQuery"
            | "answerInlineQuery"
            | "setMyCommands"
            | "restrictChatMember"
            | "banChatMember"
            | "leaveChat" => json!({ "ok": true, "result": true }),
            _ => json!({
                "ok": true,
                "result": {
                    "message_id": seq,
                    "document": { "file_id": format!("SBX_FILE_{seq}") },
                    "photo": [{ "file_id": format!("SBX_PHOTO_{seq}") }],
                    "video": { "file_id": format!("SBX_VIDEO_{seq}") },
                    "audio": { "file_id": format!("SBX_AUDIO_{seq}") }
                }
            }),
        }
    }
}

#[async_trait]
impl TelegramTransport for SandboxTelegramTransport {
    async fn call(
        &self,
        _token: &str,
        method: &str,
        params: Map<String, Value>,
    ) -> TelegramResponse {
        let mock = self.mock_response(method, &params);
        self.calls
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .push(InterceptedCall {
                method: method.to_string(),
                params,
                response: Some(mock.clone()),
                sandbox: true,
            });
        TelegramResponse {
            ok: true,
            result: mock.get("result").cloned(),
            error_code: None,
            description: None,
            retry_after: 0,
            http_status: 200,
        }
    }

    async fn send_multipart(
        &self,
        _token: &str,
        method: &str,
        mut params: Map<String, Value>,
        _file_field: &str,
        filename: &str,
        _bytes: Vec<u8>,
    ) -> TelegramResponse {
        params.insert("file_name".into(), json!(filename));
        let mock = self.mock_response(method, &params);
        self.calls
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .push(InterceptedCall {
                method: method.to_string(),
                params,
                response: Some(mock.clone()),
                sandbox: true,
            });
        TelegramResponse {
            ok: true,
            result: mock.get("result").cloned(),
            error_code: None,
            description: None,
            retry_after: 0,
            http_status: 200,
        }
    }

    fn is_sandbox(&self) -> bool {
        true
    }
}

/// Wraps a real HTTP transport and records every Bot API call for Live Simulator tracing.
pub struct TracingTelegramTransport {
    inner: Arc<dyn TelegramTransport>,
    calls: Mutex<Vec<InterceptedCall>>,
}

impl TracingTelegramTransport {
    pub fn new(inner: Arc<dyn TelegramTransport>) -> Self {
        Self {
            inner,
            calls: Mutex::new(Vec::new()),
        }
    }

    pub fn take_calls(&self) -> Vec<InterceptedCall> {
        let mut guard = self.calls.lock().unwrap_or_else(|e| e.into_inner());
        std::mem::take(&mut *guard)
    }
}

#[async_trait]
impl TelegramTransport for TracingTelegramTransport {
    async fn call(
        &self,
        token: &str,
        method: &str,
        params: Map<String, Value>,
    ) -> TelegramResponse {
        let res = self.inner.call(token, method, params.clone()).await;
        let resp_val = json!({
            "ok": res.ok,
            "result": res.result,
            "error_code": res.error_code,
            "description": res.description,
        });
        self.calls
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .push(InterceptedCall {
                method: method.to_string(),
                params,
                response: Some(resp_val),
                sandbox: false,
            });
        res
    }

    async fn send_multipart(
        &self,
        token: &str,
        method: &str,
        mut params: Map<String, Value>,
        file_field: &str,
        filename: &str,
        bytes: Vec<u8>,
    ) -> TelegramResponse {
        let res = self
            .inner
            .send_multipart(token, method, params.clone(), file_field, filename, bytes)
            .await;
        params.insert("file_name".into(), json!(filename));
        let resp_val = json!({
            "ok": res.ok,
            "result": res.result,
            "error_code": res.error_code,
            "description": res.description,
        });
        self.calls
            .lock()
            .unwrap_or_else(|e| e.into_inner())
            .push(InterceptedCall {
                method: method.to_string(),
                params,
                response: Some(resp_val),
                sandbox: false,
            });
        res
    }
}
