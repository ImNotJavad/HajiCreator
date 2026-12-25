use std::sync::Arc;
use std::time::{Duration, Instant};

use async_trait::async_trait;
use dashmap::DashMap;
use haji_domain::crypto::{mask_token, sha256_hex};
use reqwest::multipart::{Form, Part};
use serde_json::{Map, Value};
use tokio::sync::Mutex;
use tracing::warn;

use super::{TelegramResponse, TelegramTransport};

const NOISE_ERRORS: &[&str] = &[
    "message is not modified",
    "message to delete not found",
    "message can't be deleted",
    "message to edit not found",
    "bot was blocked by the user",
    "user is deactivated",
    "chat not found",
    "bot was kicked",
    "have no rights to send",
    "query is too old",
];

/// Minimum spacing per bot token (~28 req/s) to stay safely under Telegram's 30 req/s global limit.
const PER_BOT_MIN_SPACING: Duration = Duration::from_millis(36);
const MAX_BOT_PACERS: usize = 10_000;
const PACER_IDLE_TTL: Duration = Duration::from_secs(600);

fn is_noise(desc: &str) -> bool {
    let lower = desc.to_lowercase();
    NOISE_ERRORS.iter().any(|n| lower.contains(n))
}

#[derive(Clone)]
pub struct HttpTelegramTransport {
    client: reqwest::Client,
    api_base: String,
    bot_pacers: Arc<DashMap<String, Arc<Mutex<Instant>>>>,
}

impl HttpTelegramTransport {
    pub fn new() -> Self {
        let client = reqwest::Client::builder()
            .connect_timeout(Duration::from_secs(5))
            .timeout(Duration::from_secs(15))
            .pool_max_idle_per_host(64)
            .build()
            .unwrap_or_else(|_| reqwest::Client::new());
        Self {
            client,
            api_base: "https://api.telegram.org".to_string(),
            bot_pacers: Arc::new(DashMap::new()),
        }
    }

    pub fn with_base_url(mut self, base: impl Into<String>) -> Self {
        self.api_base = base.into().trim_end_matches('/').to_string();
        self
    }

    fn prune_pacers_if_needed(&self) {
        if self.bot_pacers.len() < MAX_BOT_PACERS {
            return;
        }
        let now = Instant::now();
        self.bot_pacers.retain(|_, mutex| {
            mutex
                .try_lock()
                .map(|last| now.saturating_duration_since(*last) < PACER_IDLE_TTL)
                .unwrap_or(true)
        });
        if self.bot_pacers.len() >= (MAX_BOT_PACERS * 9) / 10 {
            let drop_target = self.bot_pacers.len() / 2;
            let keys: Vec<String> = self
                .bot_pacers
                .iter()
                .take(drop_target)
                .map(|e| e.key().clone())
                .collect();
            for k in keys {
                self.bot_pacers.remove(&k);
            }
        }
    }

    async fn pace_token(&self, token: &str) {
        self.prune_pacers_if_needed();
        let key = sha256_hex(token);
        let pacer = self
            .bot_pacers
            .entry(key)
            .or_insert_with(|| {
                let init = Instant::now()
                    .checked_sub(PER_BOT_MIN_SPACING)
                    .unwrap_or_else(Instant::now);
                Arc::new(Mutex::new(init))
            })
            .clone();

        let sleep_for = {
            let mut next_allowed = pacer.lock().await;
            let now = Instant::now();
            if now < *next_allowed {
                let wait = *next_allowed - now;
                *next_allowed += PER_BOT_MIN_SPACING;
                Some(wait)
            } else {
                *next_allowed = now + PER_BOT_MIN_SPACING;
                None
            }
        };
        if let Some(d) = sleep_for {
            tokio::time::sleep(d).await;
        }
    }

    fn value_to_form_string(v: &Value) -> String {
        match v {
            Value::String(s) => s.clone(),
            Value::Number(n) => n.to_string(),
            Value::Bool(b) => if *b { "true" } else { "false" }.to_string(),
            other => other.to_string(),
        }
    }

    fn parse_response(method: &str, token: &str, status: u16, body: Value) -> TelegramResponse {
        let ok = body.get("ok").and_then(Value::as_bool).unwrap_or(false);
        let error_code = body.get("error_code").and_then(Value::as_i64);
        let description = body
            .get("description")
            .and_then(Value::as_str)
            .map(ToString::to_string);
        let retry_after = if error_code == Some(429) || status == 429 {
            body.get("parameters")
                .and_then(|p| p.get("retry_after"))
                .and_then(Value::as_u64)
                .unwrap_or(5)
        } else {
            0
        };

        if !ok {
            let desc_str = description.as_deref().unwrap_or("");
            if !is_noise(desc_str) {
                warn!(
                    method = method,
                    status = status,
                    code = ?error_code,
                    desc = %mask_token(desc_str, Some(token)),
                    "Telegram API returned error"
                );
            }
        }

        TelegramResponse {
            ok,
            result: body.get("result").cloned(),
            error_code,
            description,
            retry_after,
            http_status: status,
        }
    }
}

impl Default for HttpTelegramTransport {
    fn default() -> Self {
        Self::new()
    }
}

#[async_trait]
impl TelegramTransport for HttpTelegramTransport {
    async fn call(
        &self,
        token: &str,
        method: &str,
        params: Map<String, Value>,
    ) -> TelegramResponse {
        if token.trim().is_empty() {
            return TelegramResponse::network_error("empty bot token");
        }
        let url = format!("{}/bot{}/{}", self.api_base, token, method);
        let form_pairs: Vec<(String, String)> = params
            .iter()
            .filter(|(_, v)| !v.is_null())
            .map(|(k, v)| (k.clone(), Self::value_to_form_string(v)))
            .collect();

        // Up to 2 retries for transient 5xx or short 429 (<= 3s)
        for attempt in 0..3u8 {
            self.pace_token(token).await;
            match self.client.post(&url).form(&form_pairs).send().await {
                Ok(resp) => {
                    let status = resp.status().as_u16();
                    let parsed = match resp.json::<Value>().await {
                        Ok(json) => Self::parse_response(method, token, status, json),
                        Err(e) => {
                            warn!(method = method, status = status, err = %mask_token(&e.to_string(), Some(token)), "invalid JSON from Telegram");
                            TelegramResponse {
                                ok: false,
                                result: None,
                                error_code: None,
                                description: Some("invalid JSON".to_string()),
                                retry_after: 0,
                                http_status: status,
                            }
                        }
                    };
                    if parsed.ok || attempt == 2 {
                        return parsed;
                    }
                    if parsed.retry_after > 0 && parsed.retry_after <= 3 {
                        tokio::time::sleep(Duration::from_secs(parsed.retry_after)).await;
                        continue;
                    }
                    if matches!(status, 502..=504) {
                        tokio::time::sleep(Duration::from_millis(300 * u64::from(attempt + 1)))
                            .await;
                        continue;
                    }
                    return parsed;
                }
                Err(e) => {
                    let safe = mask_token(&e.to_string(), Some(token));
                    warn!(method = method, attempt = attempt, err = %safe, "Telegram HTTP call failed");
                    if attempt == 2 {
                        return TelegramResponse::network_error(safe);
                    }
                    tokio::time::sleep(Duration::from_millis(250 * u64::from(attempt + 1))).await;
                }
            }
        }
        TelegramResponse::network_error("retries exhausted")
    }

    async fn send_multipart(
        &self,
        token: &str,
        method: &str,
        params: Map<String, Value>,
        file_field: &str,
        filename: &str,
        bytes: Vec<u8>,
    ) -> TelegramResponse {
        if token.trim().is_empty() {
            return TelegramResponse::network_error("empty bot token");
        }
        self.pace_token(token).await;
        let url = format!("{}/bot{}/{}", self.api_base, token, method);
        let mut form = Form::new();
        for (k, v) in &params {
            if !v.is_null() {
                form = form.text(k.clone(), Self::value_to_form_string(v));
            }
        }
        let part = Part::bytes(bytes).file_name(filename.to_string());
        form = form.part(file_field.to_string(), part);

        match self
            .client
            .post(&url)
            .timeout(Duration::from_secs(60))
            .multipart(form)
            .send()
            .await
        {
            Ok(resp) => {
                let status = resp.status().as_u16();
                match resp.json::<Value>().await {
                    Ok(json) => Self::parse_response(method, token, status, json),
                    Err(e) => {
                        warn!(method = method, status = status, err = %mask_token(&e.to_string(), Some(token)), "invalid multipart JSON from Telegram");
                        TelegramResponse {
                            ok: false,
                            result: None,
                            error_code: None,
                            description: Some("invalid multipart JSON".to_string()),
                            retry_after: 0,
                            http_status: status,
                        }
                    }
                }
            }
            Err(e) => {
                let safe = mask_token(&e.to_string(), Some(token));
                warn!(method = method, err = %safe, "Telegram multipart upload failed");
                TelegramResponse::network_error(safe)
            }
        }
    }
}
