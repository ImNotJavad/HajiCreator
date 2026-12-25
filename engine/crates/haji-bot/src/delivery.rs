use std::path::{Component, Path, PathBuf};

use argon2::{Argon2, PasswordHash, PasswordVerifier};
use chrono::{Duration, Utc};
use haji_domain::crypto::constant_time_eq;
use haji_domain::jalali::{now_time_tehran, today_tehran};
use haji_domain::models::{MediaBundle, MediaItem, User};
use haji_domain::telegram::Keyboards;
use haji_domain::text::{escape_html, number_format, truncate_html_safe};
use haji_infra::db::pool::log_db_warn;
use haji_infra::db::Repository;
use haji_infra::telegram::TelegramApi;
use rand::seq::SliceRandom;
use serde_json::{json, Map, Value};
use tracing::warn;

use crate::config::BotRuntimeConfig;

const MAX_TELEGRAM_UPLOAD_BYTES: u64 = 50 * 1024 * 1024; // 50 MB Bot API upload limit

fn is_safe_button_url(url: &str) -> bool {
    let low = url.trim().to_ascii_lowercase();
    low.starts_with("https://") || low.starts_with("http://") || low.starts_with("tg://")
}

/// Shared media bundle delivery service for both Master Bot and Child Bots.
#[derive(Clone)]
pub struct MediaDelivery {
    pub repo: Repository,
    pub config: BotRuntimeConfig,
}

impl MediaDelivery {
    pub fn new(repo: Repository, config: BotRuntimeConfig) -> Self {
        Self { repo, config }
    }

    /// Offloads CPU-heavy bcrypt/argon2 password verification to Tokio's blocking thread pool.
    pub async fn verify_password(&self, bundle: &MediaBundle, input: &str) -> bool {
        let Some(stored) = bundle.password.as_deref() else {
            return true;
        };
        if stored.is_empty() {
            return true;
        }
        if stored.starts_with("$2y$") || stored.starts_with("$2b$") || stored.starts_with("$2a$") {
            let normalized = if let Some(rest) = stored.strip_prefix("$2y$") {
                format!("$2b${rest}")
            } else {
                stored.to_string()
            };
            let input_owned = input.to_string();
            return tokio::task::spawn_blocking(move || {
                bcrypt::verify(&input_owned, &normalized).unwrap_or(false)
            })
            .await
            .unwrap_or(false);
        }

        if stored.starts_with("$argon2") {
            let stored_owned = stored.to_string();
            let input_owned = input.to_string();
            return tokio::task::spawn_blocking(move || {
                PasswordHash::new(&stored_owned)
                    .ok()
                    .map(|parsed| {
                        Argon2::default()
                            .verify_password(input_owned.as_bytes(), &parsed)
                            .is_ok()
                    })
                    .unwrap_or(false)
            })
            .await
            .unwrap_or(false);
        }

        // Legacy plaintext password auto-upgrade to bcrypt upon first valid match
        if constant_time_eq(stored, input) {
            let input_owned = input.to_string();
            if let Ok(Ok(hashed)) = tokio::task::spawn_blocking(move || {
                bcrypt::hash(&input_owned, bcrypt::DEFAULT_COST)
            })
            .await
            {
                if let Err(e) = self
                    .repo
                    .update_bundle_password_hash(bundle.id, &hashed)
                    .await
                {
                    log_db_warn("verify_password.upgrade_hash", &e);
                }
            }
            return true;
        }
        false
    }

    #[allow(clippy::too_many_arguments)]
    pub async fn send_bundle_to_telegram(
        &self,
        tg: &TelegramApi,
        bundle: &MediaBundle,
        items: &[MediaItem],
        user: Option<&mut User>,
        chat_id: i64,
        first_name: &str,
        bot_id: Option<i64>,
    ) -> bool {
        if items.is_empty() {
            return false;
        }

        // Atomically claim download slot BEFORE sending media (prevents concurrent max_downloads bypass!)
        let uid = user.as_ref().map(|u| u.id);
        match self
            .repo
            .record_download_atomic(bundle.id, uid, "telegram")
            .await
        {
            Ok(true) => {}
            Ok(false) => {
                tg.send_message(
                    "😕 متأسفیم! محدودیت دانلود این رسانه به پایان رسیده است.",
                    None,
                    None,
                    Some(chat_id),
                )
                .await;
                return false;
            }
            Err(e) => {
                log_db_warn("send_bundle.record_download_atomic", &e);
                return false;
            }
        }

        let is_master = bot_id.is_none();
        let likes_on = is_master && self.repo.setting_is("like_active").await.unwrap_or(false);
        let album_on = if is_master {
            self.repo.setting_is("album").await.unwrap_or(false)
        } else {
            true
        };
        let del_mode = if is_master {
            self.repo
                .setting_raw("del_mode", "off")
                .await
                .unwrap_or_else(|_| "off".to_string())
        } else {
            "off".to_string()
        };
        let del_time = if is_master {
            self.repo
                .setting_int("del_time", 30)
                .await
                .unwrap_or(30)
                .max(0)
        } else {
            0
        };

        let mut sent_ids: Vec<i64> = Vec::new();
        let mut notice_id: Option<i64> = None;

        if del_mode == "edit" && del_time > 0 {
            let notice = tg
                .send_message(
                    &format!(
                        "⏱ این رسانه تا {del_time} ثانیه دیگر به‌طور خودکار پاک می‌شود؛ لطفاً پیش از حذف آن را در «پیام‌های ذخیره» (Saved Messages) ذخیره کنید."
                    ),
                    None,
                    None,
                    Some(chat_id),
                )
                .await;
            notice_id = notice.message_id();
        }

        if is_master {
            self.render_ad(tg, user.as_deref(), chat_id, "front", first_name)
                .await;
        }

        let count = items.len();
        let display_dl = bundle.downloads_count + 1;
        let all_albumable = items.iter().all(|i| {
            i.telegram_file_id
                .as_deref()
                .map(|s| !s.is_empty())
                .unwrap_or(false)
                && matches!(
                    i.item_type.as_str(),
                    "photo" | "video" | "audio" | "document"
                )
        });

        if album_on && !likes_on && count > 1 && count <= 10 && all_albumable {
            let mut media = Vec::with_capacity(count);
            for (idx, item) in items.iter().enumerate() {
                let mut entry = json!({
                    "type": item.item_type,
                    "media": item.telegram_file_id.as_deref().unwrap_or(""),
                });
                if idx == 0 {
                    let cap = self
                        .build_item_caption(bundle, true, display_dl, is_master)
                        .await;
                    if !cap.is_empty() {
                        entry["caption"] = json!(cap);
                        entry["parse_mode"] = json!("HTML");
                    }
                }
                media.push(entry);
            }
            let res = tg.send_media_group(&Value::Array(media), chat_id).await;
            if res.ok {
                if let Some(arr) = res.result.as_ref().and_then(Value::as_array) {
                    for msg in arr {
                        if let Some(mid) = msg.get("message_id").and_then(Value::as_i64) {
                            sent_ids.push(mid);
                        }
                    }
                }
            }
        }

        if sent_ids.is_empty() {
            for (idx, item) in items.iter().enumerate() {
                let is_last = idx == count - 1;
                let cap = self
                    .build_item_caption(bundle, is_last, display_dl, is_master)
                    .await;
                let kb = if likes_on && is_last {
                    Some(Keyboards::like_inline(
                        bundle.id,
                        bundle.likes_count,
                        bundle.dislikes_count,
                    ))
                } else {
                    None
                };

                if let Some(mid) = self
                    .send_single_item(tg, item, chat_id, &cap, kb.as_deref())
                    .await
                {
                    sent_ids.push(mid);
                } else {
                    tg.send_message(
                        "⚠️ یکی از فایل‌های این مجموعه ارسال نشد؛ لطفاً دوباره تلاش کنید.",
                        None,
                        None,
                        Some(chat_id),
                    )
                    .await;
                }
            }
        }

        if sent_ids.is_empty() {
            if let Err(e) = self.repo.release_download_slot(bundle.id).await {
                log_db_warn("send_bundle.release_slot", &e);
            }
            if let Some(nid) = notice_id {
                tg.delete_message(nid, Some(chat_id)).await;
            }
            tg.send_message(
                "❌ در ارسال رسانه خطایی رخ داد. لطفاً چند لحظه بعد دوباره تلاش کنید.",
                None,
                None,
                Some(chat_id),
            )
            .await;
            return false;
        }

        if del_mode != "off" && del_time > 0 {
            let due_at = Utc::now() + Duration::seconds(del_time);
            for &mid in &sent_ids {
                if let Err(e) = self
                    .repo
                    .insert_scheduled_deletion(bot_id, chat_id, mid, "delete", due_at)
                    .await
                {
                    log_db_warn("send_bundle.schedule_del", &e);
                }
            }
            if let Some(nid) = notice_id {
                if let Err(e) = self
                    .repo
                    .insert_scheduled_deletion(bot_id, chat_id, nid, "edit", due_at)
                    .await
                {
                    log_db_warn("send_bundle.schedule_edit", &e);
                }
            }
            if del_mode == "delete" {
                tg.send_message(
                    &format!(
                        "👆 لطفاً رسانهٔ ارسالی را در «پیام‌های ذخیره» فوروارد کنید؛ این پیام تا {del_time} ثانیه دیگر حذف می‌شود."
                    ),
                    None,
                    sent_ids.last().copied(),
                    Some(chat_id),
                )
                .await;
            }
        }

        if is_master {
            self.render_ad(tg, user.as_deref(), chat_id, "back", first_name)
                .await;
        }

        if bundle.max_downloads > 0 {
            let remain = (bundle.max_downloads - (bundle.downloads_count + 1)).max(0);
            tg.send_message(
                &format!("📌 تعداد دانلود باقی‌مانده: {}", number_format(remain)),
                None,
                None,
                Some(chat_id),
            )
            .await;
        }

        if let Some(u) = user {
            u.step = None;
            u.step_payload = None;
            if let Err(e) = self.repo.update_user_step(u.id, None, None).await {
                log_db_warn("send_bundle.clear_step", &e);
            }
        }

        true
    }

    pub async fn build_item_caption(
        &self,
        bundle: &MediaBundle,
        is_last: bool,
        display_dl: i64,
        is_master: bool,
    ) -> String {
        let cap = bundle.caption.as_deref().unwrap_or("");
        let cap_empty = cap.trim().is_empty();

        let mut parts: Vec<String> = Vec::new();
        if !cap_empty {
            parts.push(escape_html(cap));
        }

        if is_master {
            let mode = self
                .repo
                .setting_raw("caption_mode", "off")
                .await
                .unwrap_or_else(|_| "off".to_string());
            let global = self
                .repo
                .setting_raw("caption", "")
                .await
                .unwrap_or_default();
            let count_on = self.repo.setting_is("count_caption").await.unwrap_or(false);

            if (mode == "all" || (mode == "nocaption" && cap_empty)) && !global.is_empty() {
                parts.push(escape_html(&global));
            }
            if is_last && count_on {
                parts.push(format!("📥 تعداد دانلودها: {}", number_format(display_dl)));
            }
        }

        truncate_html_safe(&parts.join("\n\n"), 1020)
    }

    async fn send_single_item(
        &self,
        tg: &TelegramApi,
        item: &MediaItem,
        chat_id: i64,
        caption: &str,
        reply_markup: Option<&str>,
    ) -> Option<i64> {
        let supports_caption = !matches!(item.item_type.as_str(), "sticker" | "video_note");

        if let Some(fid) = item.telegram_file_id.as_deref().filter(|s| !s.is_empty()) {
            let mut params = Map::new();
            params.insert("chat_id".into(), json!(chat_id));
            params.insert(item.item_type.clone(), json!(fid));
            if let Some(rm) = reply_markup {
                params.insert("reply_markup".into(), json!(rm));
            }
            if supports_caption && !caption.is_empty() {
                params.insert("caption".into(), json!(caption));
                params.insert("parse_mode".into(), json!("HTML"));
            }
            if matches!(item.item_type.as_str(), "document" | "video") {
                if let Some(th) = item.telegram_thumb_id.as_deref().filter(|s| !s.is_empty()) {
                    params.insert("thumbnail".into(), json!(th));
                }
            }
            let res = tg.send_media(&item.item_type, params).await;
            return if res.ok { res.message_id() } else { None };
        }

        if let (Some(disk), Some(rel_path)) = (&item.storage_disk, &item.storage_path) {
            let Some(full_path) = self.resolve_storage_path(disk, rel_path) else {
                warn!(
                    item_id = item.id,
                    disk = disk,
                    "Blocked invalid/traversal storage path"
                );
                return None;
            };
            let Ok(meta) = tokio::fs::metadata(&full_path).await else {
                return None;
            };
            if meta.len() > MAX_TELEGRAM_UPLOAD_BYTES {
                warn!(
                    item_id = item.id,
                    size = meta.len(),
                    "Skipping file exceeding 50MB Bot API upload limit"
                );
                return None;
            }
            if let Ok(bytes) = tokio::fs::read(&full_path).await {
                let (method, field) = match item.item_type.as_str() {
                    "photo" => ("sendPhoto", "photo"),
                    "video" => ("sendVideo", "video"),
                    "animation" => ("sendAnimation", "animation"),
                    "audio" => ("sendAudio", "audio"),
                    "voice" => ("sendVoice", "voice"),
                    "sticker" => ("sendSticker", "sticker"),
                    "video_note" => ("sendVideoNote", "video_note"),
                    _ => ("sendDocument", "document"),
                };
                let mut params = Map::new();
                params.insert("chat_id".into(), json!(chat_id));
                if let Some(rm) = reply_markup {
                    params.insert("reply_markup".into(), json!(rm));
                }
                if supports_caption && !caption.is_empty() {
                    params.insert("caption".into(), json!(caption));
                    params.insert("parse_mode".into(), json!("HTML"));
                }
                let fname = item
                    .original_name
                    .as_deref()
                    .filter(|s| !s.is_empty())
                    .unwrap_or("file.bin");
                let res = tg.send_multipart(method, params, field, fname, bytes).await;
                if let Some(extracted) = res.extract_uploaded_file_id(field) {
                    if let Err(e) = self.repo.update_item_file_id(item.id, &extracted).await {
                        log_db_warn("send_single_item.cache_file_id", &e);
                    }
                }
                return if res.ok { res.message_id() } else { None };
            }
        }
        None
    }

    /// Strict path-traversal-hardened storage resolver: rejects absolute paths, `..`, and symlink escapes.
    pub fn resolve_storage_path(&self, disk: &str, rel_path: &str) -> Option<PathBuf> {
        let rel = Path::new(rel_path);
        if rel_path.trim().is_empty()
            || rel.is_absolute()
            || rel.components().any(|c| {
                matches!(
                    c,
                    Component::ParentDir | Component::RootDir | Component::Prefix(_)
                )
            })
        {
            return None;
        }
        let base = match disk {
            "public" => self.config.storage_root.join("public"),
            "local" | "private" => self.config.storage_root.join("private"),
            _ => return None,
        };
        let canon_base = std::fs::canonicalize(&base).ok()?;
        let canon_full = std::fs::canonicalize(canon_base.join(rel)).ok()?;
        if !canon_full.starts_with(&canon_base) {
            return None;
        }
        Some(canon_full)
    }

    async fn render_ad(
        &self,
        tg: &TelegramApi,
        user: Option<&User>,
        chat_id: i64,
        position: &str,
        first_name: &str,
    ) {
        if !self.repo.setting_is("ad_active").await.unwrap_or(false) {
            return;
        }
        let Ok(candidates) = self.repo.active_ads_at(position).await else {
            return;
        };
        let Some(ad) = candidates.choose(&mut rand::thread_rng()) else {
            return;
        };

        if ad.kind == "telegram_media" {
            if let (Some(fchat), Some(fmsg)) = (ad.telegram_chat_id, ad.telegram_message_id) {
                if fchat != 0 && fmsg > 0 {
                    tg.copy_message(chat_id, fchat, fmsg).await;
                    return;
                }
            }
        }

        let text = ad.text.as_deref().unwrap_or("").trim();
        if !text.is_empty() {
            let now = Utc::now();
            let raw_name = if !first_name.is_empty() {
                first_name
            } else {
                user.map(|u| u.name.as_str()).unwrap_or("کاربر")
            };
            let formatted = text
                .replace("{NAME}", &escape_html(raw_name))
                .replace("{DATE}", &today_tehran(now))
                .replace("{TIME}", &now_time_tehran(now))
                .replace("{BOTUSER}", &escape_html(tg.configured_username()))
                .replace(
                    "{ID}",
                    &user
                        .and_then(|u| u.telegram_id)
                        .map(|i| i.to_string())
                        .unwrap_or_default(),
                );
            let kb = ad
                .target_url
                .as_deref()
                .filter(|u| is_safe_button_url(u))
                .map(|url| {
                    let label = ad
                        .title
                        .as_deref()
                        .filter(|t| !t.is_empty())
                        .unwrap_or("🔗 مشاهده");
                    Keyboards::inline(vec![vec![json!({"text": label, "url": url.trim()})]])
                });
            tg.send_message(&formatted, kb.as_deref(), None, Some(chat_id))
                .await;
        }
    }
}
