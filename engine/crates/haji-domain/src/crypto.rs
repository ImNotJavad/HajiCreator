use aes::Aes256;
use base64::engine::general_purpose::STANDARD as B64;
use base64::Engine;
use cbc::cipher::{block_padding::Pkcs7, BlockDecryptMut, KeyIvInit};
use hmac::{Hmac, Mac};
use regex::Regex;
use serde::Deserialize;
use sha2::{Digest, Sha256};
use std::sync::OnceLock;
use subtle::ConstantTimeEq;

use crate::error::{DomainError, DomainResult};

type Aes256CbcDec = cbc::Decryptor<Aes256>;
type HmacSha256 = Hmac<Sha256>;

#[derive(Debug, Deserialize)]
struct LaravelPayload {
    iv: String,
    value: String,
    mac: String,
}

/// Parse Laravel `APP_KEY` (`base64:...` or raw 32-byte key).
pub fn parse_laravel_app_key(app_key: &str) -> DomainResult<[u8; 32]> {
    let trimmed = app_key.trim();
    let raw = if let Some(b64) = trimmed.strip_prefix("base64:") {
        B64.decode(b64)
            .map_err(|e| DomainError::Crypto(format!("invalid base64 APP_KEY: {e}")))?
    } else {
        trimmed.as_bytes().to_vec()
    };

    if raw.len() != 32 {
        return Err(DomainError::Crypto(format!(
            "expected 32-byte AES-256 key, got {} bytes",
            raw.len()
        )));
    }
    let mut key = [0u8; 32];
    key.copy_from_slice(&raw);
    Ok(key)
}

/// Decrypt a Laravel `Crypt::encrypt` / `Crypt::encryptString` / Eloquent `'encrypted'` cast value.
/// Automatically handles both serialized PHP strings (`s:N:"...";`) and raw strings.
pub fn decrypt_laravel_value(encoded: &str, app_key: &str) -> DomainResult<String> {
    let key = parse_laravel_app_key(app_key)?;

    let json_bytes = B64
        .decode(encoded.trim())
        .map_err(|e| DomainError::Crypto(format!("invalid outer base64: {e}")))?;

    let payload: LaravelPayload = serde_json::from_slice(&json_bytes)
        .map_err(|e| DomainError::Crypto(format!("invalid payload json: {e}")))?;

    // Verify HMAC-SHA256(iv_b64 + value_b64, key) in constant time
    let mut mac = HmacSha256::new_from_slice(&key)
        .map_err(|e| DomainError::Crypto(format!("hmac init: {e}")))?;
    mac.update(payload.iv.as_bytes());
    mac.update(payload.value.as_bytes());
    let expected_mac = hex::encode(mac.finalize().into_bytes());

    if !constant_time_eq(&expected_mac, &payload.mac.to_ascii_lowercase()) {
        return Err(DomainError::Crypto("MAC verification failed".to_string()));
    }

    let iv = B64
        .decode(&payload.iv)
        .map_err(|e| DomainError::Crypto(format!("invalid iv base64: {e}")))?;
    if iv.len() != 16 {
        return Err(DomainError::Crypto(format!(
            "invalid iv length: {}",
            iv.len()
        )));
    }
    let mut ciphertext = B64
        .decode(&payload.value)
        .map_err(|e| DomainError::Crypto(format!("invalid value base64: {e}")))?;

    let plaintext = Aes256CbcDec::new((&key).into(), iv.as_slice().into())
        .decrypt_padded_mut::<Pkcs7>(&mut ciphertext)
        .map_err(|e| DomainError::Crypto(format!("AES-256-CBC decrypt failed: {e}")))?;

    let s = String::from_utf8(plaintext.to_vec())
        .map_err(|e| DomainError::Crypto(format!("invalid utf8 plaintext: {e}")))?;

    // Unwrap PHP `serialize($string)` if stored via Eloquent `encrypted` cast (`s:LEN:"...";`)
    if s == "N;" {
        Ok(String::new())
    } else if let Some(unserialized) = unwrap_php_serialized_string(&s) {
        Ok(unserialized)
    } else {
        Ok(s)
    }
}

/// Detect whether a stored value is a Laravel encrypted JSON payload (`base64({"iv":...,"value":...,"mac":...})`).
pub fn looks_like_laravel_payload(raw: &str) -> bool {
    let trimmed = raw.trim();
    if trimmed.len() < 40 {
        return false;
    }
    let Ok(bytes) = B64.decode(trimmed) else {
        return false;
    };
    serde_json::from_slice::<LaravelPayload>(&bytes).is_ok()
}

/// Try decrypting a Laravel encrypted value with primary `APP_KEY` and optional `APP_PREVIOUS_KEYS`.
pub fn decrypt_laravel_with_keys(
    encoded: &str,
    primary_key: Option<&str>,
    previous_keys: &[String],
) -> DomainResult<String> {
    let mut last_err = DomainError::Crypto("APP_KEY is not configured".to_string());
    if let Some(primary) = primary_key {
        if !primary.trim().is_empty() {
            match decrypt_laravel_value(encoded, primary) {
                Ok(v) => return Ok(v),
                Err(e) => last_err = e,
            }
        }
    }
    for prev in previous_keys {
        if !prev.trim().is_empty() {
            match decrypt_laravel_value(encoded, prev) {
                Ok(v) => return Ok(v),
                Err(e) => last_err = e,
            }
        }
    }
    Err(last_err)
}

/// Safely resolve a Laravel secret column:
/// - If it is a Laravel encrypted payload, decrypt using primary/previous keys; return `None` on decryption failure
///   (NEVER returning raw ciphertext as if it were a plaintext credential).
/// - Otherwise treat it as plaintext (e.g., unit tests or unencrypted fixture).
pub fn resolve_laravel_secret_opt(
    raw: &str,
    app_key: Option<&str>,
    previous_keys: &[String],
) -> Option<String> {
    let trimmed = raw.trim();
    if trimmed.is_empty() {
        return None;
    }
    if looks_like_laravel_payload(trimmed) {
        return decrypt_laravel_with_keys(trimmed, app_key, previous_keys)
            .ok()
            .filter(|s| !s.trim().is_empty());
    }
    Some(trimmed.to_string())
}

/// Backward-compatible wrapper returning empty string if an encrypted payload fails decryption.
pub fn resolve_laravel_secret(raw: &str, app_key: Option<&str>) -> String {
    resolve_laravel_secret_opt(raw, app_key, &[]).unwrap_or_default()
}

fn unwrap_php_serialized_string(input: &str) -> Option<String> {
    let rest = input.strip_prefix("s:")?;
    let (len_str, after_len) = rest.split_once(":\"")?;
    let expected_len: usize = len_str.parse().ok()?;
    let inner = after_len.strip_suffix("\";")?;
    if inner.len() == expected_len {
        Some(inner.to_string())
    } else {
        None
    }
}

/// Constant-time equality comparison for secrets & webhook tokens without leaking length.
pub fn constant_time_eq(a: &str, b: &str) -> bool {
    let da = Sha256::digest(a.as_bytes());
    let db = Sha256::digest(b.as_bytes());
    bool::from(da.ct_eq(&db))
}

/// Compute Master Bot webhook secret compatible with `TelegramClient::webhookSecret()`.
pub fn compute_webhook_secret(
    explicit: Option<&str>,
    install_key: &str,
    bot_token: &str,
) -> String {
    if let Some(exp) = explicit {
        if !exp.trim().is_empty() {
            return exp.trim().to_string();
        }
    }
    if install_key.is_empty() || install_key == "CHANGE-ME" || bot_token.is_empty() {
        return String::new();
    }
    let mut hasher = Sha256::new();
    hasher.update(install_key.as_bytes());
    hasher.update(bot_token.as_bytes());
    let digest = hex::encode(hasher.finalize());
    digest[..24].to_string()
}

pub fn sha256_hex(input: &str) -> String {
    let mut hasher = Sha256::new();
    hasher.update(input.as_bytes());
    hex::encode(hasher.finalize())
}

pub fn md5_hex(input: &str) -> String {
    let mut hasher = md5::Md5::new();
    hasher.update(input.as_bytes());
    hex::encode(hasher.finalize())
}

/// Mask Telegram bot tokens (prefixed, bare, or URL-encoded) before writing any log message.
pub fn mask_token(text: &str, active_token: Option<&str>) -> String {
    static BOT_RE: OnceLock<Regex> = OnceLock::new();
    static BARE_RE: OnceLock<Regex> = OnceLock::new();
    let re_bot =
        BOT_RE.get_or_init(|| Regex::new(r"bot\d{5,}(?::|%3[aA])[A-Za-z0-9_-]{10,}").unwrap());
    let re_bare =
        BARE_RE.get_or_init(|| Regex::new(r"\b\d{5,}(?::|%3[aA])[A-Za-z0-9_-]{20,}").unwrap());
    let mut masked = re_bot.replace_all(text, "bot[REDACTED]").into_owned();
    masked = re_bare.replace_all(&masked, "[REDACTED]").into_owned();
    if let Some(tok) = active_token {
        if !tok.is_empty() {
            masked = masked.replace(tok, "[REDACTED]");
            let encoded = tok.replace(':', "%3A");
            masked = masked.replace(&encoded, "[REDACTED]");
            let encoded_lo = tok.replace(':', "%3a");
            masked = masked.replace(&encoded_lo, "[REDACTED]");
        }
    }
    masked.replace(['\r', '\n'], " ")
}
