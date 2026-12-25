pub mod broadcast;
pub mod child;
pub mod config;
pub mod delivery;
pub mod master;
pub mod scheduler;

#[cfg(test)]
mod tests {
    use std::sync::Arc;

    use chrono::{Duration, Utc};
    use haji_infra::ai::AiClient;
    use haji_infra::cache::EngineCache;
    use haji_infra::db::pool::Db;
    use haji_infra::db::Repository;
    use haji_infra::feeds::FeedClient;
    use haji_infra::telegram::sandbox::SandboxTelegramTransport;
    use haji_infra::telegram::TelegramApi;
    use serde_json::json;

    use crate::broadcast::BroadcastWorker;
    use crate::child::ChildBotEngine;
    use crate::config::BotRuntimeConfig;
    use crate::master::MasterBotEngine;
    use crate::scheduler::MaintenanceScheduler;

    async fn setup_test_repo() -> Repository {
        let db = Db::connect("sqlite::memory:").await.unwrap();
        let schema = r#"
            CREATE TABLE users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                telegram_id INTEGER UNIQUE,
                name TEXT NOT NULL DEFAULT 'کاربر',
                telegram_username TEXT,
                email TEXT,
                password TEXT,
                role TEXT NOT NULL DEFAULT 'user',
                permissions TEXT,
                step TEXT,
                step_payload TEXT,
                is_banned INTEGER NOT NULL DEFAULT 0,
                ban_until TEXT,
                flood_until TEXT,
                violations INTEGER NOT NULL DEFAULT 0,
                coins INTEGER NOT NULL DEFAULT 50,
                referred_by INTEGER,
                referral_code TEXT,
                bot_slots INTEGER NOT NULL DEFAULT 2,
                joined_jalali TEXT,
                avatar_url TEXT,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE managed_bots (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                uuid TEXT UNIQUE NOT NULL,
                owner_id INTEGER NOT NULL,
                name TEXT NOT NULL,
                username TEXT NOT NULL,
                bot_token TEXT,
                webhook_secret TEXT NOT NULL,
                template_slug TEXT NOT NULL DEFAULT 'blank',
                is_active INTEGER NOT NULL DEFAULT 1,
                is_sandbox INTEGER NOT NULL DEFAULT 0,
                welcome_text TEXT,
                fallback_text TEXT,
                settings TEXT,
                blueprint_code TEXT,
                members_count INTEGER NOT NULL DEFAULT 0,
                last_update_at TEXT,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE bot_nodes (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bot_id INTEGER NOT NULL,
                parent_id INTEGER,
                title TEXT NOT NULL,
                node_type TEXT NOT NULL DEFAULT 'message',
                display_mode TEXT NOT NULL DEFAULT 'reply',
                trigger_value TEXT,
                response_text TEXT,
                bundle_id INTEGER,
                url TEXT,
                payload_json TEXT,
                required_channel TEXT,
                coin_cost INTEGER NOT NULL DEFAULT 0,
                max_clicks INTEGER,
                clicks_count INTEGER NOT NULL DEFAULT 0,
                expires_at TEXT,
                lock_code TEXT,
                auto_edit INTEGER NOT NULL DEFAULT 0,
                row_order INTEGER NOT NULL DEFAULT 0,
                col_order INTEGER NOT NULL DEFAULT 0,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE bot_members (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bot_id INTEGER NOT NULL,
                user_telegram_id INTEGER NOT NULL,
                user_id INTEGER,
                name TEXT NOT NULL DEFAULT 'کاربر',
                username TEXT,
                phone TEXT,
                phone_verified_at TEXT,
                captcha_verified_at TEXT,
                wallet_address TEXT,
                role TEXT NOT NULL DEFAULT 'user',
                step TEXT,
                step_payload TEXT,
                current_menu_id INTEGER,
                coins INTEGER NOT NULL DEFAULT 0,
                score INTEGER NOT NULL DEFAULT 0,
                referrals_count INTEGER NOT NULL DEFAULT 0,
                referred_by_tg_id INTEGER,
                is_banned INTEGER NOT NULL DEFAULT 0,
                violations INTEGER NOT NULL DEFAULT 0,
                warns_count INTEGER NOT NULL DEFAULT 0,
                muted_until TEXT,
                flood_until TEXT,
                created_at TEXT,
                updated_at TEXT,
                UNIQUE(bot_id, user_telegram_id)
            );
            CREATE TABLE lock_channels (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bot_id INTEGER,
                channel_identifier TEXT NOT NULL,
                title TEXT,
                invite_link TEXT,
                kind TEXT NOT NULL DEFAULT 'public',
                is_active INTEGER NOT NULL DEFAULT 1,
                expires_at TEXT,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE bot_text_rules (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bot_id INTEGER NOT NULL,
                rule_type TEXT NOT NULL DEFAULT 'replace',
                pattern TEXT NOT NULL,
                replacement TEXT,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE bot_kv_entries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bot_id INTEGER NOT NULL,
                scope TEXT NOT NULL DEFAULT 'global',
                "key" TEXT NOT NULL,
                bot_member_id INTEGER,
                member_scope_key INTEGER NOT NULL DEFAULT 0,
                value TEXT,
                numeric_value INTEGER NOT NULL DEFAULT 0,
                created_at TEXT,
                updated_at TEXT,
                UNIQUE(bot_id, scope, "key", member_scope_key)
            );
            CREATE TABLE bot_support_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bot_id INTEGER NOT NULL,
                bot_member_id INTEGER NOT NULL,
                sender_role TEXT NOT NULL DEFAULT 'member',
                body TEXT NOT NULL,
                is_read INTEGER NOT NULL DEFAULT 0,
                replied_at TEXT,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE airdrop_claims (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bot_id INTEGER NOT NULL,
                bot_member_id INTEGER NOT NULL,
                wallet_address TEXT NOT NULL,
                amount INTEGER NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending',
                tx_hash TEXT,
                processed_at TEXT,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE media_bundles (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                code TEXT UNIQUE NOT NULL,
                title TEXT,
                caption TEXT,
                password TEXT,
                max_downloads INTEGER NOT NULL DEFAULT 0,
                downloads_count INTEGER NOT NULL DEFAULT 0,
                likes_count INTEGER NOT NULL DEFAULT 0,
                dislikes_count INTEGER NOT NULL DEFAULT 0,
                is_public INTEGER NOT NULL DEFAULT 0,
                is_active INTEGER NOT NULL DEFAULT 1,
                category_id INTEGER,
                uploader_id INTEGER,
                bot_id INTEGER,
                uploaded_jalali TEXT,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE media_items (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bundle_id INTEGER NOT NULL,
                source TEXT NOT NULL DEFAULT 'telegram',
                type TEXT NOT NULL,
                telegram_file_id TEXT,
                telegram_thumb_id TEXT,
                storage_disk TEXT,
                storage_path TEXT,
                original_name TEXT,
                mime_type TEXT,
                file_size_bytes INTEGER NOT NULL DEFAULT 0,
                sort_order INTEGER NOT NULL DEFAULT 0,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE media_downloads (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bundle_id INTEGER NOT NULL,
                user_id INTEGER,
                ip_hash TEXT,
                source TEXT NOT NULL DEFAULT 'telegram',
                created_at TEXT
            );
            CREATE TABLE media_reactions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bundle_id INTEGER NOT NULL,
                user_id INTEGER NOT NULL,
                is_like INTEGER NOT NULL,
                created_at TEXT,
                updated_at TEXT,
                UNIQUE(bundle_id, user_id)
            );
            CREATE TABLE ad_banners (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                kind TEXT NOT NULL DEFAULT 'text',
                telegram_chat_id INTEGER,
                telegram_message_id INTEGER,
                title TEXT,
                text TEXT,
                image_path TEXT,
                target_url TEXT,
                position TEXT NOT NULL DEFAULT 'back',
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE bot_flows (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                trigger_type TEXT NOT NULL DEFAULT 'button',
                trigger_value TEXT NOT NULL,
                response_text TEXT NOT NULL,
                inline_buttons TEXT,
                show_in_main_menu INTEGER NOT NULL DEFAULT 0,
                show_in_bot_commands INTEGER NOT NULL DEFAULT 0,
                sort_order INTEGER NOT NULL DEFAULT 0,
                is_active INTEGER NOT NULL DEFAULT 1,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE bot_settings (
                "key" TEXT PRIMARY KEY,
                value TEXT,
                updated_at TEXT
            );
            CREATE TABLE tickets (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER NOT NULL,
                subject TEXT,
                status TEXT NOT NULL DEFAULT 'open',
                channel TEXT NOT NULL DEFAULT 'telegram',
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE ticket_messages (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                ticket_id INTEGER NOT NULL,
                sender_id INTEGER,
                sender_role TEXT NOT NULL DEFAULT 'user',
                body TEXT NOT NULL,
                telegram_message_id INTEGER,
                attachment_path TEXT,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE web_login_tokens (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER,
                telegram_id INTEGER NOT NULL,
                token_hash TEXT UNIQUE NOT NULL,
                expires_at TEXT NOT NULL,
                used_at TEXT,
                created_at TEXT
            );
            CREATE TABLE broadcasts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                created_by INTEGER,
                mode TEXT NOT NULL DEFAULT 'web_text',
                message_text TEXT,
                from_chat_id INTEGER,
                telegram_message_id INTEGER,
                target_filter TEXT NOT NULL DEFAULT 'all',
                status TEXT NOT NULL DEFAULT 'pending',
                last_user_id INTEGER NOT NULL DEFAULT 0,
                total_targets INTEGER NOT NULL DEFAULT 0,
                ok_count INTEGER NOT NULL DEFAULT 0,
                fail_count INTEGER NOT NULL DEFAULT 0,
                started_at TEXT,
                finished_at TEXT,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE bot_broadcasts (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bot_id INTEGER NOT NULL,
                audience TEXT NOT NULL DEFAULT 'all',
                message_text TEXT NOT NULL,
                button_text TEXT,
                button_url TEXT,
                last_member_id INTEGER NOT NULL DEFAULT 0,
                total_targets INTEGER NOT NULL DEFAULT 0,
                ok_count INTEGER NOT NULL DEFAULT 0,
                fail_count INTEGER NOT NULL DEFAULT 0,
                status TEXT NOT NULL DEFAULT 'pending',
                started_at TEXT,
                finished_at TEXT,
                created_at TEXT,
                updated_at TEXT
            );
            CREATE TABLE scheduled_deletions (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                bot_id INTEGER,
                chat_id INTEGER NOT NULL,
                message_id INTEGER NOT NULL,
                action TEXT NOT NULL DEFAULT 'delete',
                due_at TEXT NOT NULL,
                created_at TEXT
            );
            CREATE TABLE daily_stats (
                date_jalali TEXT PRIMARY KEY,
                date_gregorian TEXT NOT NULL,
                total_users INTEGER NOT NULL DEFAULT 0,
                new_users INTEGER NOT NULL DEFAULT 0,
                total_downloads INTEGER NOT NULL DEFAULT 0,
                unique_downloads INTEGER NOT NULL DEFAULT 0,
                created_at TEXT,
                updated_at TEXT
            );
        "#;
        for stmt in schema.split(';') {
            let trimmed = stmt.trim();
            if !trimmed.is_empty() {
                db.execute(trimmed, vec![]).await.unwrap();
            }
        }
        Repository::new(db, Arc::new(EngineCache::new()), None)
    }

    #[tokio::test]
    async fn child_bot_nested_menu_coins_ai_and_group_moderation_work_end_to_end() {
        let repo = setup_test_repo().await;
        repo.db
            .execute(
                "INSERT INTO users (id, telegram_id, name, role) VALUES (1, 1001, 'Owner', 'owner')",
                vec![],
            )
            .await
            .unwrap();
        let settings = json!({
            "coin_welcome": 30,
            "anti_link": true,
            "max_warns": 2,
            "warn_action": "mute",
            "group_autodel_seconds": 30
        })
        .to_string();
        repo.db
            .execute(
                "INSERT INTO managed_bots (id, uuid, owner_id, name, username, bot_token, webhook_secret, is_active, welcome_text, settings) \
                 VALUES (1, 'bot-uuid-1', 1, 'تست ربات', 'test_child_bot', '123:TOKEN', 'sec123', 1, 'سلام {NAME}! سکه: {COIN}', ?)",
                vec![settings.into()],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO bot_nodes (id, bot_id, title, node_type, display_mode, response_text, coin_cost, is_active) \
                 VALUES (10, 1, '💎 بخش ویژه', 'message', 'reply', 'خوش آمدی به VIP!', 15, 1)",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO bot_nodes (id, bot_id, title, node_type, display_mode, response_text, payload_json, is_active) \
                 VALUES (11, 1, '🤖 دستیار هوشمند', 'ai_chat', 'reply', 'سوالت رو بپرس:', '{\"ai_model\":\"gemini-4-hydrogen\"}', 1)",
                vec![],
            )
            .await
            .unwrap();

        let bot = repo.find_bot_by_uuid("bot-uuid-1").await.unwrap().unwrap();
        let transport = Arc::new(SandboxTelegramTransport::new("member", "test_child_bot"));
        let tg = TelegramApi::new(
            transport.clone(),
            repo.cache.clone(),
            "123:TOKEN",
            "test_child_bot",
        );
        let cfg = BotRuntimeConfig {
            antispam_test_relaxed: true,
            ..Default::default()
        };
        let engine = ChildBotEngine::new(
            repo.clone(),
            cfg,
            FeedClient::new(),
            AiClient::new(String::new(), "gemini-4-hydrogen".into(), true, None),
        );

        // 1. /start creates member with 30 coins and escapes HTML in first_name
        engine
            .dispatch(
                &bot,
                &tg,
                json!({
                    "update_id": 1,
                    "message": {
                        "message_id": 100,
                        "from": {"id": 5005, "first_name": "<b>Ali</b>"},
                        "chat": {"id": 5005, "type": "private"},
                        "text": "/start"
                    }
                }),
            )
            .await;
        let calls = transport.take_calls();
        assert_eq!(calls.len(), 1);
        let welcome_sent = calls[0]
            .params
            .get("text")
            .and_then(|v| v.as_str())
            .unwrap();
        assert!(welcome_sent.contains("&lt;b&gt;Ali&lt;/b&gt;"));
        assert!(welcome_sent.contains("30"));

        // 2. Paid button deducts 15 coins atomically
        engine
            .dispatch(
                &bot,
                &tg,
                json!({
                    "update_id": 2,
                    "message": {
                        "message_id": 101,
                        "from": {"id": 5005, "first_name": "Ali"},
                        "chat": {"id": 5005, "type": "private"},
                        "text": "💎 بخش ویژه"
                    }
                }),
            )
            .await;
        let calls = transport.take_calls();
        assert!(calls[0]
            .params
            .get("text")
            .unwrap()
            .as_str()
            .unwrap()
            .contains("VIP"));
        let mem = repo.find_member(1, 5005).await.unwrap().unwrap();
        assert_eq!(mem.coins, 15);

        // 3. AI Chat node in sandbox mode returns mock preview and persists interaction_id
        engine
            .dispatch(
                &bot,
                &tg,
                json!({
                    "update_id": 3,
                    "message": {
                        "message_id": 102,
                        "from": {"id": 5005, "first_name": "Ali"},
                        "chat": {"id": 5005, "type": "private"},
                        "text": "🤖 دستیار هوشمند"
                    }
                }),
            )
            .await;
        transport.take_calls();
        engine
            .dispatch(
                &bot,
                &tg,
                json!({
                    "update_id": 4,
                    "message": {
                        "message_id": 103,
                        "from": {"id": 5005, "first_name": "Ali"},
                        "chat": {"id": 5005, "type": "private"},
                        "text": "سلام ربات!"
                    }
                }),
            )
            .await;
        let calls = transport.take_calls();
        assert!(calls[0]
            .params
            .get("text")
            .unwrap()
            .as_str()
            .unwrap()
            .contains("gemini-4-hydrogen"));

        // 4. Group Moderation anti-link warns then mutes on 2nd strike & schedules auto-delete
        for i in 0..2 {
            engine
                .dispatch(
                    &bot,
                    &tg,
                    json!({
                        "update_id": 10 + i,
                        "message": {
                            "message_id": 200 + i,
                            "from": {"id": 5005, "first_name": "Ali"},
                            "chat": {"id": -100555, "type": "supergroup"},
                            "text": "بیا اینجا https://spam.example.com"
                        }
                    }),
                )
                .await;
        }
        let mod_calls = transport.take_calls();
        assert!(mod_calls.iter().any(|c| c.method == "deleteMessage"));
        assert!(mod_calls.iter().any(|c| c.method == "restrictChatMember"));
        let due = repo
            .fetch_due_deletions(Utc::now() + Duration::seconds(60), 10)
            .await
            .unwrap();
        assert!(!due.is_empty());
    }

    #[tokio::test]
    async fn master_bot_delivery_password_upgrade_broadcast_and_scheduler_work() {
        let repo = setup_test_repo().await;
        let transport = Arc::new(SandboxTelegramTransport::new("member", "haji_master_bot"));
        let tg = TelegramApi::new(
            transport.clone(),
            repo.cache.clone(),
            "999:MASTER",
            "haji_master_bot",
        );
        let cfg = BotRuntimeConfig {
            master_token: "999:MASTER".into(),
            master_username: "haji_master_bot".into(),
            owner_id: 7777,
            ..Default::default()
        };
        let master = MasterBotEngine::new(repo.clone(), cfg.clone());

        // Seed bundle with legacy plaintext password & 1 file
        repo.db
            .execute(
                "INSERT INTO media_bundles (id, code, title, password, max_downloads, is_active) \
                 VALUES (1, 'PASS1', 'فایل رمزدار', 'secret99', 5, 1)",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO media_items (id, bundle_id, source, type, telegram_file_id) \
                 VALUES (1, 1, 'telegram', 'document', 'DOC_ID_1')",
                vec![],
            )
            .await
            .unwrap();

        // 1. /start GETFILEPASS1 prompts for password
        master
            .dispatch(
                &tg,
                json!({
                    "update_id": 1,
                    "message": {
                        "message_id": 1,
                        "from": {"id": 4001, "first_name": "Reza"},
                        "chat": {"id": 4001, "type": "private"},
                        "text": "/start GETFILEPASS1"
                    }
                }),
            )
            .await;
        let calls = transport.take_calls();
        assert!(calls[0]
            .params
            .get("text")
            .unwrap()
            .as_str()
            .unwrap()
            .contains("رمز عبور"));

        // 2. Sending correct password upgrades password to bcrypt and delivers document
        master
            .dispatch(
                &tg,
                json!({
                    "update_id": 2,
                    "message": {
                        "message_id": 2,
                        "from": {"id": 4001, "first_name": "Reza"},
                        "chat": {"id": 4001, "type": "private"},
                        "text": "secret99"
                    }
                }),
            )
            .await;
        let calls = transport.take_calls();
        assert!(calls.iter().any(|c| c.method == "sendDocument"));
        let upgraded = repo.find_bundle_by_id(1).await.unwrap().unwrap();
        assert!(upgraded.password.unwrap().starts_with("$2"));
        assert_eq!(upgraded.downloads_count, 1);

        // 3. /weblogin writes SHA-256 token to web_login_tokens
        master
            .dispatch(
                &tg,
                json!({
                    "update_id": 3,
                    "message": {
                        "message_id": 3,
                        "from": {"id": 4001, "first_name": "Reza"},
                        "chat": {"id": 4001, "type": "private"},
                        "text": "/weblogin"
                    }
                }),
            )
            .await;
        let calls = transport.take_calls();
        assert!(calls[0]
            .params
            .get("text")
            .unwrap()
            .as_str()
            .unwrap()
            .contains("کد یک‌بارمصرف"));

        // 4. Broadcast worker delivers using keyset cursor and marks completed
        repo.db
            .execute(
                "INSERT INTO broadcasts (id, mode, message_text, target_filter, status, total_targets) \
                 VALUES (1, 'web_text', 'اطلاعیه مهم Rust!', 'all', 'running', 1)",
                vec![],
            )
            .await
            .unwrap();
        let bc_worker = BroadcastWorker::new(repo.clone(), transport.clone(), cfg.clone());
        bc_worker.process_master_broadcast(1).await.unwrap();
        let bc = repo.find_master_broadcast(1).await.unwrap().unwrap();
        assert_eq!(bc.status, "completed");
        assert_eq!(bc.ok_count, 1);

        // 5. MaintenanceScheduler processes expired deletions, locks, and daily stats
        repo.insert_scheduled_deletion(
            None,
            4001,
            888,
            "delete",
            Utc::now() - Duration::seconds(5),
        )
        .await
        .unwrap();
        let sched = MaintenanceScheduler::new(repo.clone(), transport.clone(), cfg);
        let (done, total) = sched.run_deletions(50).await.unwrap();
        assert_eq!((done, total), (1, 1));
        let (jalali, users, _, dls) = sched.run_daily_stats().await.unwrap();
        assert!(!jalali.is_empty());
        assert_eq!(users, 1);
        assert_eq!(dls, 1);
    }

    #[tokio::test]
    async fn child_security_gates_node_locks_kv_withdraw_and_child_broadcast_work() {
        let repo = setup_test_repo().await;
        repo.db
            .execute("INSERT INTO users (id, telegram_id, name, role) VALUES (1, 1001, 'Owner', 'owner')", vec![])
            .await
            .unwrap();
        let settings = json!({
            "coin_welcome": 100,
            "captcha_enabled": true,
            "phone_lock_enabled": true,
            "phone_iran_only": true,
            "min_withdraw": 40
        })
        .to_string();
        repo.db
            .execute(
                "INSERT INTO managed_bots (id, uuid, owner_id, name, username, bot_token, webhook_secret, is_active, welcome_text, settings) \
                 VALUES (2, 'bot-uuid-2', 1, 'ایردراپ <پرو>', 'air_bot', '222:TOKEN', 'sec222', 1, 'خوش آمدی {NAME} امتیاز: {GETDB_XP}', ?)",
                vec![settings.into()],
            )
            .await
            .unwrap();

        // Secret code + max_clicks=1 node, expired node, db_inc node, wallet & withdraw nodes
        let past = (Utc::now() - Duration::hours(2))
            .format("%Y-%m-%d %H:%M:%S")
            .to_string();
        repo.db
            .execute(
                "INSERT INTO bot_nodes (id, bot_id, title, node_type, display_mode, response_text, lock_code, max_clicks, is_active) \
                 VALUES (20, 2, '🔐 جایزه مخفی', 'message', 'reply', 'کد جایزه: WIN100', 'OPEN99', 1, 1)",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO bot_nodes (id, bot_id, title, node_type, display_mode, response_text, expires_at, is_active) \
                 VALUES (21, 2, '⏳ منقضی', 'message', 'reply', 'قدیمی', ?, 1)",
                vec![past.into()],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO bot_nodes (id, bot_id, title, node_type, display_mode, trigger_value, payload_json, is_active) \
                 VALUES (22, 2, '⭐ امتیاز روزانه', 'db_inc', 'reply', 'XP', '{\"scope\":\"score\",\"delta\":10}', 1)",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO bot_nodes (id, bot_id, title, node_type, display_mode, is_active) \
                 VALUES (23, 2, '💼 کیف پول', 'wallet', 'reply', 1)",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO bot_nodes (id, bot_id, title, node_type, display_mode, is_active) \
                 VALUES (24, 2, '💸 برداشت', 'withdraw', 'reply', 1)",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO bot_text_rules (bot_id, rule_type, pattern, replacement, is_active) VALUES (2, 'replace', 'WIN100', 'MEGA-PRIZE', 1)",
                vec![],
            )
            .await
            .unwrap();

        let bot = repo.find_bot_by_uuid("bot-uuid-2").await.unwrap().unwrap();
        let transport = Arc::new(SandboxTelegramTransport::new("member", "air_bot"));
        let tg = TelegramApi::new(
            transport.clone(),
            repo.cache.clone(),
            "222:TOKEN",
            "air_bot",
        );
        let cfg = BotRuntimeConfig {
            antispam_test_relaxed: true,
            ..Default::default()
        };
        let engine = ChildBotEngine::new(
            repo.clone(),
            cfg.clone(),
            FeedClient::new(),
            AiClient::new(String::new(), "gemini-4-hydrogen".into(), true, None),
        );

        let send = |uid: i64, text: &str| {
            json!({
                "update_id": uid,
                "message": {
                    "message_id": uid,
                    "from": {"id": 6001, "first_name": "Nima"},
                    "chat": {"id": 6001, "type": "private"},
                    "text": text
                }
            })
        };

        // 1. /start triggers Captcha PNG
        engine.dispatch(&bot, &tg, send(1, "/start")).await;
        let c1 = transport.take_calls();
        assert_eq!(c1[0].method, "sendPhoto");
        let mem = repo.find_member(2, 6001).await.unwrap().unwrap();
        assert_eq!(mem.step.as_deref(), Some("child_captcha"));
        let expected_cap = mem.step_payload.clone().unwrap();

        // 2. Solving captcha triggers Iran-only phone gate
        engine.dispatch(&bot, &tg, send(2, &expected_cap)).await;
        let _ = transport.take_calls();
        let mem = repo.find_member(2, 6001).await.unwrap().unwrap();
        assert!(mem.captcha_verified_at.is_some());
        assert_eq!(mem.step.as_deref(), Some("child_phone"));

        // 3. Non-Iran phone rejected, Iran +98912... accepted
        engine
            .dispatch(
                &bot,
                &tg,
                json!({
                    "update_id": 3,
                    "message": {
                        "message_id": 3,
                        "from": {"id": 6001, "first_name": "Nima"},
                        "chat": {"id": 6001, "type": "private"},
                        "contact": {"phone_number": "+14155551234", "user_id": 6001}
                    }
                }),
            )
            .await;
        let bad_phone = transport.take_calls();
        assert!(bad_phone[0].params["text"]
            .as_str()
            .unwrap()
            .contains("+98"));

        engine
            .dispatch(
                &bot,
                &tg,
                json!({
                    "update_id": 4,
                    "message": {
                        "message_id": 4,
                        "from": {"id": 6001, "first_name": "Nima"},
                        "chat": {"id": 6001, "type": "private"},
                        "contact": {"phone_number": "+989121234567", "user_id": 6001}
                    }
                }),
            )
            .await;
        transport.take_calls();
        let mem = repo.find_member(2, 6001).await.unwrap().unwrap();
        assert!(mem.phone_verified_at.is_some());

        // 4. Expired node rejected
        engine.dispatch(&bot, &tg, send(5, "⏳ منقضی")).await;
        let exp_calls = transport.take_calls();
        assert!(exp_calls[0].params["text"]
            .as_str()
            .unwrap()
            .contains("پایان رسیده"));

        // 5. Secret code node + text replacement rule + max_clicks=1 exhausted on 2nd try
        engine.dispatch(&bot, &tg, send(6, "🔐 جایزه مخفی")).await;
        transport.take_calls();
        engine.dispatch(&bot, &tg, send(7, "OPEN99")).await;
        let ok_secret = transport.take_calls();
        assert!(ok_secret[0].params["text"]
            .as_str()
            .unwrap()
            .contains("MEGA-PRIZE"));

        engine.dispatch(&bot, &tg, send(8, "🔐 جایزه مخفی")).await;
        transport.take_calls();
        engine.dispatch(&bot, &tg, send(9, "OPEN99")).await;
        let full_calls = transport.take_calls();
        assert!(full_calls[0].params["text"]
            .as_str()
            .unwrap()
            .contains("ظرفیت"));

        // 6. KV db_inc + wallet + withdraw AirdropClaim
        engine
            .dispatch(&bot, &tg, send(10, "⭐ امتیاز روزانه"))
            .await;
        transport.take_calls();
        assert_eq!(repo.find_member(2, 6001).await.unwrap().unwrap().score, 10);

        engine.dispatch(&bot, &tg, send(11, "💼 کیف پول")).await;
        transport.take_calls();
        engine
            .dispatch(&bot, &tg, send(12, "TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t"))
            .await;
        transport.take_calls();
        engine.dispatch(&bot, &tg, send(13, "💸 برداشت")).await;
        transport.take_calls();
        engine.dispatch(&bot, &tg, send(14, "۵۰")).await; // Persian digits!
        let wd_calls = transport.take_calls();
        assert!(wd_calls[0].params["text"]
            .as_str()
            .unwrap()
            .contains("درخواست برداشت"));
        assert_eq!(repo.find_member(2, 6001).await.unwrap().unwrap().coins, 50);

        // 7. Utility text + /help HTML escaping
        engine.dispatch(&bot, &tg, send(15, "font Haji")).await;
        engine.dispatch(&bot, &tg, send(16, "/help")).await;
        let util_calls = transport.take_calls();
        assert!(util_calls[0].params["text"]
            .as_str()
            .unwrap()
            .contains("Bold Serif"));
        assert!(util_calls[1].params["text"]
            .as_str()
            .unwrap()
            .contains("&lt;پرو&gt;"));

        // 8. Child bot async broadcast
        repo.db
            .execute(
                "INSERT INTO bot_broadcasts (id, bot_id, audience, message_text, status) VALUES (1, 2, 'verified', 'پیام ویژه اعضا', 'pending')",
                vec![],
            )
            .await
            .unwrap();
        let bc = BroadcastWorker::new(repo.clone(), transport.clone(), cfg);
        bc.process_child_broadcast(1).await.unwrap();
        let done_bc = repo.find_child_broadcast(1).await.unwrap().unwrap();
        assert_eq!(done_bc.status, "completed");
        assert_eq!(done_bc.ok_count, 1);
    }

    #[tokio::test]
    async fn security_regressions_path_traversal_isolation_gates_template_and_admin_tickets() {
        let repo = setup_test_repo().await;
        repo.db
            .execute(
                "INSERT INTO users (id, telegram_id, name, role) VALUES (1, 1001, 'Owner', 'owner')",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO users (id, telegram_id, name, role) VALUES (2, 2002, 'Customer', 'user')",
                vec![],
            )
            .await
            .unwrap();
        // Bot 1 (has phone lock) and Bot 2
        repo.db
            .execute(
                "INSERT INTO managed_bots (id, uuid, owner_id, name, username, bot_token, webhook_secret, is_active, welcome_text, settings) \
                 VALUES (1, 'sec-bot-1', 1, 'BotOne', 'bot_one', '111:ONE', 's1', 1, 'سلام {NAME}', '{\"phone_lock_enabled\":true}')",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO managed_bots (id, uuid, owner_id, name, username, bot_token, webhook_secret, is_active, welcome_text, settings) \
                 VALUES (2, 'sec-bot-2', 1, 'BotTwo', 'bot_two', '222:TWO', 's2', 1, 'سلام {NAME}', '{}')",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO bot_nodes (id, bot_id, title, node_type, display_mode, response_text, is_active) \
                 VALUES (30, 1, 'VIP Secret', 'message', 'inline', 'TOP_SECRET_NODE', 1)",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO bot_kv_entries (bot_id, scope, \"key\", member_scope_key, value) VALUES (2, 'global', 'SECRET_KEY', 0, 'SENSITIVE_DB_VALUE')",
                vec![],
            )
            .await
            .unwrap();
        // Private bundle owned by Bot 1 + path traversal item
        repo.db
            .execute(
                "INSERT INTO media_bundles (id, code, title, password, max_downloads, is_public, is_active, bot_id) \
                 VALUES (10, 'BOT1ONLY', 'Private Bot 1', 'pass123', 1, 0, 1, 1)",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO media_items (id, bundle_id, source, type, storage_disk, storage_path) \
                 VALUES (10, 10, 'web', 'document', 'local', '../../etc/passwd')",
                vec![],
            )
            .await
            .unwrap();

        let bot1 = repo.find_bot_by_uuid("sec-bot-1").await.unwrap().unwrap();
        let bot2 = repo.find_bot_by_uuid("sec-bot-2").await.unwrap().unwrap();
        let transport = Arc::new(SandboxTelegramTransport::new("member", "bot_one"));
        let tg1 = TelegramApi::new(transport.clone(), repo.cache.clone(), "111:ONE", "bot_one");
        let tg2 = TelegramApi::new(transport.clone(), repo.cache.clone(), "222:TWO", "bot_two");
        let cfg = BotRuntimeConfig {
            owner_id: 1001,
            master_token: "999:MASTER".into(),
            master_username: "haji_master".into(),
            antispam_test_relaxed: true,
            ..Default::default()
        };
        let child = ChildBotEngine::new(
            repo.clone(),
            cfg.clone(),
            FeedClient::new(),
            AiClient::new(String::new(), "gemini-4-hydrogen".into(), true, None),
        );

        // 1. Callback gate bypass blocked: unverified user clicking inline node `cnode|30` must trigger gate & NOT receive TOP_SECRET_NODE
        child
            .dispatch(
                &bot1,
                &tg1,
                json!({
                    "update_id": 100,
                    "callback_query": {
                        "id": "cb1",
                        "from": {"id": 8001, "first_name": "BypassTry"},
                        "message": {"message_id": 1, "chat": {"id": 8001, "type": "private"}},
                        "data": "cnode|30"
                    }
                }),
            )
            .await;
        let c_bypass = transport.take_calls();
        assert!(
            c_bypass.iter().any(|c| c.method == "answerCallbackQuery"
                && c.params
                    .get("text")
                    .and_then(|v| v.as_str())
                    .unwrap_or("")
                    .contains("احراز هویت")),
            "real cnode|30 callback must hit the security gate"
        );
        assert!(!c_bypass.iter().any(|c| c
            .params
            .get("text")
            .and_then(|v| v.as_str())
            .unwrap_or("")
            .contains("TOP_SECRET_NODE")));

        // 2. Contact spoofing without user_id (or wrong user_id) must be rejected
        child
            .dispatch(
                &bot1,
                &tg1,
                json!({
                    "update_id": 101,
                    "message": {
                        "message_id": 2,
                        "from": {"id": 8001, "first_name": "BypassTry"},
                        "chat": {"id": 8001, "type": "private"},
                        "contact": {"phone_number": "+989121112233"}
                    }
                }),
            )
            .await;
        transport.take_calls();
        let mem1 = repo.find_member(1, 8001).await.unwrap().unwrap();
        assert!(mem1.phone_verified_at.is_none());

        // 3. Template single-pass protection: user first_name = "{GETDB_SECRET_KEY}" must NOT expand DB secret
        child
            .dispatch(
                &bot2,
                &tg2,
                json!({
                    "update_id": 102,
                    "message": {
                        "message_id": 3,
                        "from": {"id": 8002, "first_name": "{GETDB_SECRET_KEY}"},
                        "chat": {"id": 8002, "type": "private"},
                        "text": "/start"
                    }
                }),
            )
            .await;
        let c_tpl = transport.take_calls();
        let welcome = c_tpl[0]
            .params
            .get("text")
            .and_then(|v| v.as_str())
            .unwrap();
        assert!(!welcome.contains("SENSITIVE_DB_VALUE"));
        assert!(welcome.contains("{GETDB_SECRET_KEY}"));

        // 4. Cross-bot bundle isolation: Bot 2 cannot fetch Bot 1's private bundle via `/start dl_BOT1ONLY`
        child
            .dispatch(
                &bot2,
                &tg2,
                json!({
                    "update_id": 103,
                    "message": {
                        "message_id": 4,
                        "from": {"id": 8002, "first_name": "Probe"},
                        "chat": {"id": 8002, "type": "private"},
                        "text": "/start dl_BOT1ONLY"
                    }
                }),
            )
            .await;
        let c_iso = transport.take_calls();
        assert!(c_iso[0]
            .params
            .get("text")
            .and_then(|v| v.as_str())
            .unwrap()
            .contains("یافت نشد"));

        // 5. Path traversal web media item is blocked and download slot is released (not incremented)
        let bundle = repo.find_bundle_by_id(10).await.unwrap().unwrap();
        let items = repo.bundle_items(10).await.unwrap();
        let delivery = crate::delivery::MediaDelivery::new(repo.clone(), cfg.clone());
        let delivered = delivery
            .send_bundle_to_telegram(&tg1, &bundle, &items, None, 8001, "Probe", Some(1))
            .await;
        assert!(!delivered);
        transport.take_calls();
        let after = repo.find_bundle_by_id(10).await.unwrap().unwrap();
        assert_eq!(after.downloads_count, 0);

        // 6. Scheduler does NOT fall back to master_tg when a child bot was deleted (deletes orphan row)
        repo.insert_scheduled_deletion(
            Some(99999),
            8001,
            555,
            "delete",
            Utc::now() - Duration::seconds(5),
        )
        .await
        .unwrap();
        let sched = MaintenanceScheduler::new(repo.clone(), transport.clone(), cfg.clone());
        let (done, total) = sched.run_deletions(50).await.unwrap();
        assert_eq!((done, total), (0, 1));
        assert!(
            transport.take_calls().is_empty(),
            "must not call master bot for missing child bot"
        );
        let rem = repo
            .fetch_due_deletions(Utc::now() + Duration::seconds(60), 10)
            .await
            .unwrap();
        assert!(
            rem.is_empty(),
            "orphan scheduled deletion row must be purged"
        );

        // 7. Master Bot admin ticket reply & close callbacks work end-to-end
        repo.db
            .execute(
                "INSERT INTO tickets (id, user_id, subject, status, channel) VALUES (50, 2, 'مشکل دانلود', 'open', 'telegram')",
                vec![],
            )
            .await
            .unwrap();
        let master = MasterBotEngine::new(repo.clone(), cfg);
        let master_tg = TelegramApi::new(
            transport.clone(),
            repo.cache.clone(),
            "999:MASTER",
            "haji_master",
        );
        master
            .dispatch(
                &master_tg,
                json!({
                    "update_id": 200,
                    "callback_query": {
                        "id": "cb_reply",
                        "from": {"id": 1001, "first_name": "Owner"},
                        "message": {"message_id": 10, "chat": {"id": 1001, "type": "private"}},
                        "data": "reply|2002"
                    }
                }),
            )
            .await;
        transport.take_calls();
        master
            .dispatch(
                &master_tg,
                json!({
                    "update_id": 201,
                    "message": {
                        "message_id": 11,
                        "from": {"id": 1001, "first_name": "Owner"},
                        "chat": {"id": 1001, "type": "private"},
                        "text": "مشکل شما بررسی و حل شد!"
                    }
                }),
            )
            .await;
        let reply_calls = transport.take_calls();
        assert!(reply_calls
            .iter()
            .any(|c| c.method == "sendMessage" && c.params["chat_id"] == json!(2002)));
        master
            .dispatch(
                &master_tg,
                json!({
                    "update_id": 202,
                    "callback_query": {
                        "id": "cb_close",
                        "from": {"id": 1001, "first_name": "Owner"},
                        "message": {"message_id": 12, "chat": {"id": 1001, "type": "private"}},
                        "data": "tktclose|50"
                    }
                }),
            )
            .await;
        let close_calls = transport.take_calls();
        assert!(close_calls
            .iter()
            .any(|c| c.method == "sendMessage" && c.params["chat_id"] == json!(2002)));
    }

    #[tokio::test]
    async fn phase2_p0_p1_p2_security_and_consistency_regressions() {
        let repo = setup_test_repo().await;
        repo.db
            .execute(
                "INSERT INTO users (id, telegram_id, name, role) VALUES (1, 1001, 'Owner', 'owner')",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO users (id, telegram_id, name, role) VALUES (2, 2002, 'Member', 'user')",
                vec![],
            )
            .await
            .unwrap();

        let transport = Arc::new(SandboxTelegramTransport::new("member", "haji_master"));
        let master_tg = TelegramApi::new(
            transport.clone(),
            repo.cache.clone(),
            "999:MASTER",
            "haji_master",
        );
        let cfg = BotRuntimeConfig {
            owner_id: 1001,
            master_token: "999:MASTER".into(),
            master_username: "haji_master".into(),
            antispam_test_relaxed: true,
            ..Default::default()
        };
        let master = MasterBotEngine::new(repo.clone(), cfg.clone());

        // [P1-SEC-01] Admin `/weblogin` in a group chat must NEVER generate or leak OTP into the group
        master
            .dispatch(
                &master_tg,
                json!({
                    "update_id": 501,
                    "message": {
                        "message_id": 1,
                        "from": {"id": 1001, "first_name": "Owner"},
                        "chat": {"id": -100999888, "type": "supergroup"},
                        "text": "/weblogin"
                    }
                }),
            )
            .await;
        assert!(
            transport.take_calls().is_empty(),
            "admin /weblogin in group must be silently ignored"
        );

        // [P1-SEC-02] Master like/dislike rejects child-bot bundles & inactive bundles (IDOR)
        repo.db
            .execute(
                "INSERT INTO media_bundles (id, code, title, is_active, bot_id) VALUES (70, 'CHILD70', 'Child Only', 1, 1)",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO media_bundles (id, code, title, is_active, bot_id) VALUES (71, 'INACT71', 'Inactive Master', 0, NULL)",
                vec![],
            )
            .await
            .unwrap();
        for (idx, bid) in [(502, 70), (503, 71)] {
            master
                .dispatch(
                    &master_tg,
                    json!({
                        "update_id": idx,
                        "callback_query": {
                            "id": format!("cb_{idx}"),
                            "from": {"id": 2002, "first_name": "Member"},
                            "message": {"message_id": 1, "chat": {"id": 2002, "type": "private"}},
                            "data": format!("like|{bid}")
                        }
                    }),
                )
                .await;
            let calls = transport.take_calls();
            assert!(calls[0].params["text"]
                .as_str()
                .unwrap()
                .contains("یافت نشد"));
            assert_eq!(
                repo.find_bundle_by_id(bid)
                    .await
                    .unwrap()
                    .unwrap()
                    .likes_count,
                0
            );
        }

        // [P0-3] increment_kv_entry stores exact `old + delta` in both `value` and `numeric_value`
        repo.db
            .execute(
                "INSERT INTO managed_bots (id, uuid, owner_id, name, username, bot_token, webhook_secret, is_active, is_sandbox, settings) \
                 VALUES (10, '550e8400-e29b-41d4-a716-446655440000', 1, 'LiveTokenless', 'live_bot', NULL, 's10', 1, 0, '{\"coin_welcome\":0,\"wheel_enabled\":true,\"wheel_cost\":15}')",
                vec![],
            )
            .await
            .unwrap();
        assert!(haji_infra::db::bots::is_valid_uuid(
            "550e8400-e29b-41d4-a716-446655440000"
        ));
        assert!(!haji_infra::db::bots::is_valid_uuid("not-a-uuid"));

        let v1 = repo
            .increment_kv_entry(10, "global", "HITS", None, 5)
            .await
            .unwrap();
        let v2 = repo
            .increment_kv_entry(10, "global", "HITS", None, 7)
            .await
            .unwrap();
        assert_eq!((v1, v2), (5, 12));
        let kv = repo.lookup_kv_entry(10, 0, "HITS").await.unwrap().unwrap();
        assert_eq!(kv.numeric_value, 12);
        assert_eq!(kv.value.as_deref(), Some("12"));

        // [P0-6] Nested SAVEPOINT inside enclosing dry_run tx rolls back coin debit when max_clicks fails!
        repo.db
            .execute(
                "INSERT INTO bot_members (id, bot_id, user_telegram_id, name, coins) VALUES (100, 10, 8100, 'DryUser', 50)",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO bot_nodes (id, bot_id, title, node_type, display_mode, coin_cost, max_clicks, clicks_count, is_active) \
                 VALUES (100, 10, 'Full Quota', 'message', 'reply', 20, 1, 1, 1)",
                vec![],
            )
            .await
            .unwrap();
        let dry_tx = repo.db.begin_scoped().await.unwrap();
        let dry_repo = repo.with_db_isolated_cache(dry_tx.clone());
        let outcome = dry_repo
            .debit_and_claim_node_click(100, 20, 100, true)
            .await
            .unwrap();
        assert_eq!(outcome, Err("quota"));
        let mem_in_tx = dry_repo.find_member(10, 8100).await.unwrap().unwrap();
        assert_eq!(
            mem_in_tx.coins, 50,
            "nested SAVEPOINT must roll back coin debit even inside enclosing dry_run tx"
        );
        dry_tx.rollback_scoped().await.unwrap();

        // [P1-RS-02] Live child bot with missing token marks child broadcast as `failed`, NOT `sandbox`
        repo.db
            .execute(
                "INSERT INTO bot_broadcasts (id, bot_id, audience, message_text, total_targets, status) \
                 VALUES (99, 10, 'all', 'test', 5, 'pending')",
                vec![],
            )
            .await
            .unwrap();
        let worker = BroadcastWorker::new(repo.clone(), transport.clone(), cfg.clone());
        worker.process_child_broadcast(99).await.unwrap();
        let failed_bc = repo.find_child_broadcast(99).await.unwrap().unwrap();
        assert_eq!(failed_bc.status, "failed");
        assert_eq!(failed_bc.ok_count, 0);

        // [P2-RS-01] Duplicate replica claim on freshly claimed running broadcast returns false
        repo.db
            .execute(
                "INSERT INTO broadcasts (id, mode, message_text, target_filter, status, total_targets) \
                 VALUES (55, 'web_text', 'hi', 'all', 'pending', 1)",
                vec![],
            )
            .await
            .unwrap();
        assert!(repo.claim_master_broadcast(55).await.unwrap());
        assert!(
            !repo.claim_master_broadcast(55).await.unwrap(),
            "second replica must not claim actively-running broadcast"
        );

        // [P2-RS-05] Wheel node with max_clicks=1 must NOT burn click when member has 0 coins
        repo.db
            .execute(
                "INSERT INTO bot_members (id, bot_id, user_telegram_id, name, coins) VALUES (101, 10, 8101, 'BrokeUser', 0)",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO bot_nodes (id, bot_id, title, node_type, display_mode, max_clicks, clicks_count, is_active) \
                 VALUES (101, 10, '🎡 گردونه', 'wheel', 'reply', 1, 0, 1)",
                vec![],
            )
            .await
            .unwrap();
        let bot10 = repo.find_bot_by_id(10).await.unwrap().unwrap();
        let child_engine = ChildBotEngine::new(
            repo.clone(),
            cfg.clone(),
            FeedClient::new(),
            AiClient::new(String::new(), "gemini-4-hydrogen".into(), true, None),
        );
        let child_tg = TelegramApi::new(transport.clone(), repo.cache.clone(), "tok", "live_bot");
        child_engine
            .dispatch(
                &bot10,
                &child_tg,
                json!({
                    "update_id": 600,
                    "message": {
                        "message_id": 1,
                        "from": {"id": 8101, "first_name": "BrokeUser"},
                        "chat": {"id": 8101, "type": "private"},
                        "text": "🎡 گردونه"
                    }
                }),
            )
            .await;
        transport.take_calls();
        let clicks_after = repo
            .db
            .fetch_optional("SELECT clicks_count FROM bot_nodes WHERE id = 101", vec![])
            .await
            .unwrap()
            .unwrap()
            .get_i64("clicks_count");
        assert_eq!(
            clicks_after, 0,
            "0-coin user must not burn wheel max_clicks"
        );

        // [P1-RS-06] Pending referral survives Captcha gate and credits referrer once verified!
        repo.db
            .execute(
                "INSERT INTO managed_bots (id, uuid, owner_id, name, username, bot_token, webhook_secret, is_active, settings) \
                 VALUES (11, '550e8400-e29b-41d4-a716-446655440011', 1, 'GateRefBot', 'gate_ref_bot', '11:TOK', 's11', 1, '{\"captcha_enabled\":true,\"coin_referral\":25,\"coin_welcome\":10}')",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO bot_members (id, bot_id, user_telegram_id, name, coins, captcha_verified_at) \
                 VALUES (200, 11, 9100, 'Referrer', 10, '2026-01-01 00:00:00')",
                vec![],
            )
            .await
            .unwrap();
        let bot11 = repo.find_bot_by_id(11).await.unwrap().unwrap();
        child_engine
            .dispatch(
                &bot11,
                &child_tg,
                json!({
                    "update_id": 700,
                    "message": {
                        "message_id": 1,
                        "from": {"id": 9101, "first_name": "Invitee"},
                        "chat": {"id": 9101, "type": "private"},
                        "text": "/start ref_9100"
                    }
                }),
            )
            .await;
        transport.take_calls();
        let inv = repo.find_member(11, 9101).await.unwrap().unwrap();
        assert_eq!(inv.step.as_deref(), Some("child_captcha"));
        // Referrer not yet credited before captcha is solved
        assert_eq!(repo.find_member(11, 9100).await.unwrap().unwrap().coins, 10);
        let cap_code = inv
            .step_payload
            .as_deref()
            .unwrap()
            .split('|')
            .next()
            .unwrap()
            .to_string();
        // Inline callback tap during captcha must NOT regenerate captcha code
        child_engine
            .dispatch(
                &bot11,
                &child_tg,
                json!({
                    "update_id": 701,
                    "callback_query": {
                        "id": "cb_cap",
                        "from": {"id": 9101, "first_name": "Invitee"},
                        "message": {"message_id": 2, "chat": {"id": 9101, "type": "private"}},
                        "data": "cwheel"
                    }
                }),
            )
            .await;
        transport.take_calls();
        let inv_after_cb = repo.find_member(11, 9101).await.unwrap().unwrap();
        assert!(inv_after_cb
            .step_payload
            .as_deref()
            .unwrap()
            .starts_with(&cap_code));

        // Now solve captcha -> pending referral executes automatically!
        child_engine
            .dispatch(
                &bot11,
                &child_tg,
                json!({
                    "update_id": 702,
                    "message": {
                        "message_id": 3,
                        "from": {"id": 9101, "first_name": "Invitee"},
                        "chat": {"id": 9101, "type": "private"},
                        "text": cap_code
                    }
                }),
            )
            .await;
        transport.take_calls();
        let referrer_after = repo.find_member(11, 9100).await.unwrap().unwrap();
        assert_eq!(
            referrer_after.coins, 35,
            "deferred referral reward must fire after captcha"
        );
        assert_eq!(referrer_after.referrals_count, 1);

        // [P2-RS-05] Expired child bot temp lock must NOT notify Master owner
        let past = (Utc::now() - Duration::minutes(5))
            .format("%Y-%m-%d %H:%M:%S")
            .to_string();
        repo.db
            .execute(
                "INSERT INTO lock_channels (bot_id, channel_identifier, kind, is_active, expires_at) \
                 VALUES (11, '@child_temp_ch', 'temp', 1, ?)",
                vec![past.into()],
            )
            .await
            .unwrap();
        let sched = MaintenanceScheduler::new(repo.clone(), transport.clone(), cfg);
        let expired_cnt = sched.run_expire_locks().await.unwrap();
        assert_eq!(expired_cnt, 1);
        assert!(
            transport.take_calls().is_empty(),
            "child temp lock expiration must not message Master owner"
        );

        // Sandbox child broadcast claims atomically so repeated calls NEVER double-increment `ok_count`
        repo.db
            .execute(
                "INSERT INTO managed_bots (id, uuid, owner_id, name, username, webhook_secret, is_active, is_sandbox, settings) \
                 VALUES (12, '550e8400-e29b-41d4-a716-446655440012', 1, 'SbxBot', 'sbx_bot', 's12', 1, 1, '{}')",
                vec![],
            )
            .await
            .unwrap();
        repo.db
            .execute(
                "INSERT INTO bot_broadcasts (id, bot_id, audience, message_text, total_targets, status) \
                 VALUES (100, 12, 'all', 'sandbox hi', 7, 'pending')",
                vec![],
            )
            .await
            .unwrap();
        worker.process_child_broadcast(100).await.unwrap();
        worker.process_child_broadcast(100).await.unwrap();
        let sbx_bc = repo.find_child_broadcast(100).await.unwrap().unwrap();
        assert_eq!(sbx_bc.status, "sandbox");
        assert_eq!(sbx_bc.ok_count, 7);

        // `cjoin|ref:...` callback arriving while already in `child_captcha` preserves pending referral without regenerating captcha
        child_engine
            .dispatch(
                &bot11,
                &child_tg,
                json!({
                    "update_id": 710,
                    "message": {
                        "message_id": 10,
                        "from": {"id": 9102, "first_name": "LateRef"},
                        "chat": {"id": 9102, "type": "private"},
                        "text": "/start"
                    }
                }),
            )
            .await;
        transport.take_calls();
        let late = repo.find_member(11, 9102).await.unwrap().unwrap();
        let orig_code = late.step_payload.clone().unwrap();
        child_engine
            .dispatch(
                &bot11,
                &child_tg,
                json!({
                    "update_id": 711,
                    "callback_query": {
                        "id": "cb_cjoin_ref",
                        "from": {"id": 9102, "first_name": "LateRef"},
                        "message": {"message_id": 11, "chat": {"id": 9102, "type": "private"}},
                        "data": "cjoin|ref:9100"
                    }
                }),
            )
            .await;
        transport.take_calls();
        let late_after_cb = repo.find_member(11, 9102).await.unwrap().unwrap();
        assert_eq!(
            late_after_cb.step_payload.as_deref(),
            Some(format!("{orig_code}|ref:9100").as_str())
        );
        child_engine
            .dispatch(
                &bot11,
                &child_tg,
                json!({
                    "update_id": 712,
                    "message": {
                        "message_id": 12,
                        "from": {"id": 9102, "first_name": "LateRef"},
                        "chat": {"id": 9102, "type": "private"},
                        "text": orig_code
                    }
                }),
            )
            .await;
        transport.take_calls();
        let referrer_final = repo.find_member(11, 9100).await.unwrap().unwrap();
        assert_eq!(referrer_final.referrals_count, 2);
        assert_eq!(referrer_final.coins, 60);
    }
}
