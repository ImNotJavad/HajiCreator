use std::time::Duration;

use haji_domain::crypto::resolve_laravel_secret_opt;
use haji_domain::models::{BotNode, ManagedBot};
use rand::Rng;
use serde_json::{json, Value};
use tracing::warn;

const INTERACTIONS_ENDPOINT: &str = "https://generativelanguage.googleapis.com/v1beta/interactions";
const API_REVISION: &str = "2026-05-20";
const ALLOWED_MODELS: &[&str] = &[
    "gemini-4-hydrogen",
    "gemini-4-argon",
    "gemini-4-neon",
    "gemini-3.5-flash-lite",
];

#[derive(Debug, Clone)]
pub struct AiReply {
    pub ok: bool,
    pub text: String,
    pub interaction_id: Option<String>,
    pub is_mock: bool,
}

#[derive(Clone)]
pub struct AiClient {
    http: reqwest::Client,
    default_api_key: String,
    default_model: String,
    sandbox_mock: bool,
    app_key: Option<String>,
    previous_app_keys: Vec<String>,
}

impl AiClient {
    pub fn new(
        default_api_key: String,
        default_model: String,
        sandbox_mock: bool,
        app_key: Option<String>,
    ) -> Self {
        let http = reqwest::Client::builder()
            .connect_timeout(Duration::from_secs(5))
            .timeout(Duration::from_secs(20))
            .build()
            .unwrap_or_else(|_| reqwest::Client::new());
        Self {
            http,
            default_api_key,
            default_model,
            sandbox_mock,
            app_key,
            previous_app_keys: Vec::new(),
        }
    }

    pub fn with_previous_keys(mut self, keys: Vec<String>) -> Self {
        self.previous_app_keys = keys;
        self
    }

    fn resolve_api_key(&self, bot: &ManagedBot) -> String {
        if let Some(enc) = bot.setting_str("ai_api_key_enc") {
            let trimmed = enc.trim();
            if !trimmed.is_empty() {
                match resolve_laravel_secret_opt(
                    trimmed,
                    self.app_key.as_deref(),
                    &self.previous_app_keys,
                ) {
                    Some(dec) if !dec.trim().is_empty() => return dec.trim().to_string(),
                    _ => {
                        warn!(
                            bot_id = bot.id,
                            "Failed to decrypt bot custom Gemini API key; falling back to default"
                        );
                    }
                }
            }
        }
        self.default_api_key.trim().to_string()
    }

    pub async fn reply(
        &self,
        bot: &ManagedBot,
        node: &BotNode,
        user_message: &str,
        previous_interaction_id: Option<&str>,
        is_sandbox: bool,
    ) -> AiReply {
        let payload = node.payload_json.as_ref();
        let requested_model = payload
            .and_then(|p| p.get("ai_model"))
            .and_then(Value::as_str)
            .unwrap_or(&self.default_model);
        let model = if ALLOWED_MODELS.contains(&requested_model) {
            requested_model
        } else {
            "gemini-4-hydrogen"
        };

        let custom_prompt = payload
            .and_then(|p| p.get("ai_system_prompt"))
            .and_then(Value::as_str)
            .map(str::trim)
            .unwrap_or("");
        let system_prompt = if custom_prompt.is_empty() {
            format!(
                "شما دستیار هوشمند و مودب ربات تلگرام «{}» هستید. پاسخ‌های دقیق، کوتاه و کاربردی به زبان فارسی بنویسید.",
                bot.name
            )
        } else {
            custom_prompt.to_string()
        };

        let max_tokens = payload
            .and_then(|p| p.get("ai_max_tokens"))
            .and_then(Value::as_i64)
            .unwrap_or(900)
            .clamp(128, 4096);

        let api_key = self.resolve_api_key(bot);
        if api_key.is_empty() {
            if is_sandbox && self.sandbox_mock {
                let preview: String = user_message.trim().chars().take(120).collect();
                let suffix: u64 = rand::thread_rng().gen();
                return AiReply {
                    ok: true,
                    is_mock: true,
                    interaction_id: Some(format!("sbx_{suffix:012x}")),
                    text: format!(
                        "[پیش‌نمایش شبیه‌ساز AI • {model}]\nپاسخ آزمایشی به پیام «{preview}» بر اساس دستورالعمل ربات.\n\n(برای پاسخ واقعی هوش مصنوعی، کلید GEMINI_API_KEY یا کلید اختصاصی AI را در تنظیمات ربات ثبت کنید.)"
                    ),
                };
            }
            return AiReply {
                ok: false,
                is_mock: false,
                interaction_id: None,
                text: "⚠️ کلید API دستیار هوشمند برای این ربات تنظیم نشده است. لطفاً با مدیر ربات تماس بگیرید.".to_string(),
            };
        }

        let input_clean: String = user_message.trim().chars().take(4000).collect();
        let sys_clean: String = system_prompt.chars().take(4000).collect();
        let mut body = json!({
            "model": model,
            "input": input_clean,
            "system_instruction": sys_clean,
            "generation_config": { "max_output_tokens": max_tokens }
        });

        let single_turn = payload
            .and_then(|p| p.get("ai_single_turn"))
            .and_then(Value::as_bool)
            .unwrap_or(false);
        if !single_turn {
            if let Some(prev) = previous_interaction_id {
                if !prev.is_empty() && !prev.starts_with("sbx_") {
                    body["previous_interaction_id"] = json!(prev);
                }
            }
        }

        let resp = match self
            .http
            .post(INTERACTIONS_ENDPOINT)
            .header("x-goog-api-key", api_key)
            .header("Api-Revision", API_REVISION)
            .json(&body)
            .send()
            .await
        {
            Ok(r) => r,
            Err(e) => {
                warn!(bot_id = bot.id, model = model, err = %e, "Gemini Interactions request failed");
                return AiReply {
                    ok: false,
                    is_mock: false,
                    interaction_id: None,
                    text: "❌ خطای موقت در ارتباط با سرور هوش مصنوعی.".to_string(),
                };
            }
        };

        let status = resp.status();
        if !status.is_success() {
            warn!(
                bot_id = bot.id,
                model = model,
                status = status.as_u16(),
                "Gemini Interactions returned non-2xx"
            );
            return AiReply {
                ok: false,
                is_mock: false,
                interaction_id: None,
                text: format!(
                    "❌ خطا در دریافت پاسخ از سرویس هوش مصنوعی (کد {}). لطفاً کمی بعد دوباره تلاش کنید.",
                    status.as_u16()
                ),
            };
        }

        let json_val: Value = match resp.json().await {
            Ok(v) => v,
            Err(e) => {
                warn!(bot_id = bot.id, model = model, err = %e, "Gemini Interactions returned invalid JSON");
                return AiReply {
                    ok: false,
                    is_mock: false,
                    interaction_id: None,
                    text: "⚠️ پاسخی از مدل هوشمند دریافت نشد. لطفاً سوال خود را واضح‌تر بفرستید."
                        .to_string(),
                };
            }
        };

        let text = extract_output_text(&json_val);
        if text.is_empty() {
            return AiReply {
                ok: false,
                is_mock: false,
                interaction_id: None,
                text: "⚠️ پاسخی از مدل هوشمند دریافت نشد. لطفاً سوال خود را واضح‌تر بفرستید."
                    .to_string(),
            };
        }

        AiReply {
            ok: true,
            is_mock: false,
            interaction_id: json_val
                .get("id")
                .and_then(Value::as_str)
                .map(ToString::to_string),
            text: text.chars().take(3800).collect(),
        }
    }
}

fn extract_output_text(json: &Value) -> String {
    let Some(steps) = json
        .get("steps")
        .or_else(|| json.get("outputs"))
        .and_then(Value::as_array)
    else {
        return String::new();
    };

    let mut chunks: Vec<String> = Vec::new();
    for step in steps.iter().rev() {
        let Some(obj) = step.as_object() else {
            continue;
        };
        let step_type = obj.get("type").and_then(Value::as_str);
        if let Some(st) = step_type {
            if st != "model_output" {
                if !chunks.is_empty() {
                    break;
                }
                continue;
            }
        }
        if let Some(parts) = obj.get("content").and_then(Value::as_array) {
            let mut step_texts = Vec::new();
            for p in parts {
                let ptype = p.get("type").and_then(Value::as_str).unwrap_or("text");
                if ptype == "text" {
                    if let Some(t) = p.get("text").and_then(Value::as_str) {
                        if !t.is_empty() {
                            step_texts.push(t.to_string());
                        }
                    }
                }
            }
            if !step_texts.is_empty() {
                chunks.insert(0, step_texts.join("\n"));
            }
        } else if let Some(t) = obj.get("text").and_then(Value::as_str) {
            chunks.insert(0, t.to_string());
        }
    }
    chunks.join("\n\n").trim().to_string()
}
