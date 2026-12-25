pub mod crypto;
pub mod error;
pub mod jalali;
pub mod models;
pub mod telegram;
pub mod text;
pub mod visual;

#[cfg(test)]
mod tests {
    use super::*;
    use aes::Aes256;
    use base64::engine::general_purpose::STANDARD as B64;
    use base64::Engine;
    use cbc::cipher::{block_padding::Pkcs7, BlockEncryptMut, KeyIvInit};
    use hmac::{Hmac, Mac};
    use serde_json::json;
    use sha2::Sha256;

    #[test]
    fn jalali_roundtrip_matches_php() {
        assert_eq!(jalali::gregorian_to_jalali(2026, 3, 21), (1405, 1, 1));
        assert_eq!(jalali::jalali_to_gregorian(1405, 1, 1), Some((2026, 3, 21)));
        assert_eq!(jalali::normalize_digits("۱۲۳۴۵۶۷۸۹۰"), "1234567890");
    }

    #[test]
    fn html_safe_truncation_closes_open_tags_and_strips_partial_tokens() {
        let html = format!("<b>سلام <i>{}</i></b>", "تست ".repeat(40));
        let truncated = text::truncate_html_safe(&html, 60);
        assert!(truncated.contains("</i></b>"));
        assert!(truncated.ends_with('…'));

        let partial = "<b>hello &amp; world <a href=\"https://ex";
        let t2 = text::truncate_html_safe(partial, 35);
        assert!(!t2.contains("<a"));
        assert!(t2.contains("</b>"));
    }

    #[test]
    fn webhook_secret_and_mask_token_compatible_with_laravel() {
        let sec =
            crypto::compute_webhook_secret(None, "my-install-key", "123456:ABCDEF_secret_token");
        assert_eq!(sec.len(), 24);
        let masked = crypto::mask_token(
            "error https://api.telegram.org/bot123456:ABCDEF_secret_token/sendMessage",
            Some("123456:ABCDEF_secret_token"),
        );
        assert!(!masked.contains("ABCDEF_secret_token"));
        assert!(masked.contains("bot[REDACTED]"));
    }

    #[test]
    fn laravel_aes256_cbc_encrypted_cast_decryption_works() {
        let key = [0x42u8; 32];
        let app_key = format!("base64:{}", B64.encode(key));
        let iv = [0x11u8; 16];
        let token = "987654:AAH_real_telegram_token_12345";
        let php_serialized = format!("s:{}:\"{}\";", token.len(), token);

        type Aes256CbcEnc = cbc::Encryptor<Aes256>;
        let msg = php_serialized.as_bytes();
        let mut buf = vec![0u8; msg.len() + 16];
        buf[..msg.len()].copy_from_slice(msg);
        let ct = Aes256CbcEnc::new((&key).into(), (&iv).into())
            .encrypt_padded_mut::<Pkcs7>(&mut buf, msg.len())
            .unwrap();
        let iv_b64 = B64.encode(iv);
        let val_b64 = B64.encode(ct);

        type HmacSha256 = Hmac<Sha256>;
        let mut mac = HmacSha256::new_from_slice(&key).unwrap();
        mac.update(iv_b64.as_bytes());
        mac.update(val_b64.as_bytes());
        let mac_hex = hex::encode(mac.finalize().into_bytes());

        let payload =
            B64.encode(json!({ "iv": iv_b64, "value": val_b64, "mac": mac_hex }).to_string());

        let decrypted = crypto::decrypt_laravel_value(&payload, &app_key).unwrap();
        assert_eq!(decrypted, token);
    }

    #[test]
    fn png_generators_produce_valid_png_signature() {
        let cap = visual::render_captcha_png("AB39K", 1);
        assert!(cap.starts_with(b"\x89PNG\r\n\x1a\n"));
        assert!(cap.len() > 200);

        let chart = visual::render_bar_chart_png(&[("MEM", 42), ("COI", 1200)], "HAJI STATS");
        assert!(chart.starts_with(b"\x89PNG\r\n\x1a\n"));
        assert!(chart.len() > 300);
    }

    #[test]
    fn meli_code_and_telegram_update_parsing() {
        assert!(text::validate_meli_code("0013520849").valid);
        assert!(!text::validate_meli_code("1111111111").valid);
        assert_eq!(
            text::strip_legacy_prefix("GETFILEabc123", &["GETFILE".into(), "dl_".into()]),
            "abc123"
        );

        let up = telegram::TelegramUpdate::from_value(json!({
            "update_id": 55,
            "message": {
                "message_id": 10,
                "from": {"id": 777, "first_name": "Ali", "username": "ali"},
                "chat": {"id": 777, "type": "private"},
                "text": "/start@MyBot dl_XYZ99"
            }
        }));
        assert_eq!(up.command, "start");
        assert_eq!(up.command_target.as_deref(), Some("mybot"));
        assert!(up.is_command_for("MyBot"));
        assert!(!up.is_command_for("OtherBot"));
        assert_eq!(up.command_payload, "dl_XYZ99");
        assert_eq!(up.from_id, 777);
        assert!(!up.is_edited);
    }

    #[test]
    fn finglish_utf8_and_regex_dollar_and_permissions_are_safe() {
        // Must never panic on multi-byte UTF-8 boundaries
        let res1 = text::finglish_to_persian("aسلام 😀 shسلامch");
        assert!(res1.contains("سلام"));
        assert!(res1.contains('😀'));
        assert!(res1.contains('ش'));
        assert!(res1.contains('چ'));

        // `$1` in replacement must be treated literally (NoExpand)
        let rep = text::replace_case_insensitive("price is X", "x", "$100 $0");
        assert_eq!(rep, "price is $100 $0");

        // Owner-only permissions denied for non-owner admin even with NULL permissions
        let admin = models::User {
            id: 2,
            telegram_id: Some(200),
            name: "SubAdmin".into(),
            telegram_username: None,
            role: "admin".into(),
            permissions: None,
            step: None,
            step_payload: None,
            is_banned: false,
            ban_until: None,
            flood_until: None,
            violations: 0,
            coins: 0,
            joined_jalali: None,
        };
        assert!(admin.has_permission("media"));
        assert!(!admin.has_permission("admins"));
        assert!(!admin.has_permission("bot_power"));

        // Jalali invalid days rejected
        assert_eq!(jalali::jalali_to_gregorian(1405, 7, 31), None);
        assert_eq!(jalali::jalali_to_gregorian(1405, 12, 30), None);
        assert!(jalali::jalali_to_gregorian(1403, 12, 30).is_some());

        // Encrypted payload fails closed on wrong APP_KEY (never returns raw ciphertext)
        let fake_enc = B64.encode(
            json!({"iv":"AAAAAAAAAAAAAAAAAAAAAA==","value":"BBBB","mac":"deadbeef"}).to_string(),
        );
        assert!(crypto::looks_like_laravel_payload(&fake_enc));
        assert_eq!(
            crypto::resolve_laravel_secret_opt(
                &fake_enc,
                Some("base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA="),
                &[]
            ),
            None
        );

        // Bare and URL-encoded tokens are redacted
        let m = crypto::mask_token("err 123456:AAH_abcdefghijklmnopqrstuvwxyz12345 and 123456%3AAAH_abcdefghijklmnopqrstuvwxyz12345", Some("123456:AAH_abcdefghijklmnopqrstuvwxyz12345"));
        assert!(!m.contains("AAH_abc"));

        // Wheel expected value is strictly below 15 coins
        let total_w: u32 = models::WHEEL_PRIZES.iter().map(|p| p.weight).sum();
        let weighted_sum: i64 = models::WHEEL_PRIZES
            .iter()
            .map(|p| p.reward * p.weight as i64)
            .sum();
        assert!(weighted_sum < 15 * total_w as i64);
    }
}
