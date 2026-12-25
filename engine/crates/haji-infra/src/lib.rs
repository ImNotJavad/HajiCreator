pub mod ai;
pub mod cache;
pub mod db;
pub mod feeds;
pub mod telegram;

#[cfg(test)]
mod tests {
    use super::cache::EngineCache;
    use super::db::pool::{rewrite_placeholders_pg, Db};
    use super::feeds::FeedClient;
    use std::net::IpAddr;

    #[test]
    fn postgres_placeholder_rewriter_skips_quoted_strings_and_comments() {
        let q = "SELECT * FROM users WHERE name = 'what? it''s?' -- comment ?\n AND id > ? /* block ? */ AND role = ?";
        assert_eq!(
            rewrite_placeholders_pg(q),
            "SELECT * FROM users WHERE name = 'what? it''s?' -- comment ?\n AND id > $1 /* block ? */ AND role = $2"
        );
    }

    #[tokio::test]
    async fn ssrf_guard_blocks_private_loopback_ipv6_mapped_and_dns_fail_closed() {
        let client = FeedClient::new();
        assert!(!client.is_safe_public_url("http://127.0.0.1/admin").await);
        assert!(
            !client
                .is_safe_public_url("http://169.254.169.254/latest/meta-data")
                .await
        );
        assert!(
            !client
                .is_safe_public_url("http://[::ffff:127.0.0.1]/admin")
                .await
        );
        assert!(
            !client
                .is_safe_public_url("http://[::ffff:169.254.169.254]/latest")
                .await
        );
        assert!(!client.is_safe_public_url("http://localhost./health").await);
        assert!(
            !client
                .is_safe_public_url("http://localhost:8080/health")
                .await
        );
        assert!(
            !client
                .is_safe_public_url("http://example.com:8088/internal")
                .await
        );
        assert!(!client.is_safe_public_url("file:///etc/passwd").await);
        assert!(
            !client
                .is_safe_public_url("http://user:pass@example.com")
                .await
        );
        // Unresolvable host MUST fail-closed (false)
        assert!(
            !client
                .is_safe_public_url("http://nonexistent.invalid.tld.localtest/")
                .await
        );

        assert!(FeedClient::is_public_ip(
            "8.8.8.8".parse::<IpAddr>().unwrap()
        ));
        assert!(!FeedClient::is_public_ip(
            "10.0.0.1".parse::<IpAddr>().unwrap()
        ));
        assert!(!FeedClient::is_public_ip(
            "192.168.1.5".parse::<IpAddr>().unwrap()
        ));
        assert!(!FeedClient::is_public_ip(
            "198.18.0.1".parse::<IpAddr>().unwrap()
        ));
        assert!(!FeedClient::is_public_ip(
            "::ffff:127.0.0.1".parse::<IpAddr>().unwrap()
        ));
        assert!(!FeedClient::is_public_ip(
            "64:ff9b::1".parse::<IpAddr>().unwrap()
        ));
    }

    #[tokio::test]
    async fn scoped_db_transaction_rollback_discards_mutations() {
        let db = Db::connect("sqlite::memory:").await.unwrap();
        db.execute(
            "CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)",
            vec![],
        )
        .await
        .unwrap();

        let tx = db.begin_scoped().await.unwrap();
        tx.execute(
            "INSERT INTO items (id, name) VALUES (?, ?)",
            vec![1i64.into(), "temp".into()],
        )
        .await
        .unwrap();
        let inside = tx
            .fetch_optional("SELECT name FROM items WHERE id = 1", vec![])
            .await
            .unwrap();
        assert_eq!(inside.unwrap().get_str("name"), "temp");
        tx.rollback_scoped().await.unwrap();

        let outside = db
            .fetch_optional("SELECT name FROM items WHERE id = 1", vec![])
            .await
            .unwrap();
        assert!(outside.is_none());
    }

    #[test]
    fn flood_guard_fixed_window_and_unmark_seen_work() {
        let cache = EngineCache::new();
        assert!(cache.mark_update_new("master", 100));
        assert!(!cache.mark_update_new("master", 100));
        cache.unmark_update_seen("master", 100);
        assert!(cache.mark_update_new("master", 100));

        assert_eq!(cache.record_flood_hit(1, 42, 5), 1);
        assert_eq!(cache.record_flood_hit(1, 42, 5), 2);
    }
}
