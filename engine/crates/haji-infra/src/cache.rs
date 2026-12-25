use std::collections::HashMap;
use std::time::{Duration, Instant};

use dashmap::DashMap;
use haji_domain::models::{BotFlow, BotNode, BotTextRule, LockChannel};

const MAX_SEEN_UPDATES: usize = 200_000;
const MAX_JOIN_CHECKS: usize = 100_000;
const MAX_GROUP_ADMINS: usize = 50_000;
const MAX_FLOOD_WINDOWS: usize = 100_000;
const MAX_LAST_UPDATE_TOUCH: usize = 50_000;
const MAX_BOT_CACHES: usize = 20_000;

/// Two-stage bounded DashMap cap: first prunes expired entries, and if still >= 90% full,
/// evicts half of the map so subsequent inserts stay O(1) amortized with strictly bounded RAM.
fn enforce_cap<K, V, F>(map: &DashMap<K, V>, max_cap: usize, mut is_alive: F)
where
    K: Eq + std::hash::Hash + Clone,
    F: FnMut(&V) -> bool,
{
    if map.len() < max_cap {
        return;
    }
    map.retain(|_, v| is_alive(v));
    let soft_threshold = (max_cap * 9) / 10;
    if map.len() >= soft_threshold {
        let drop_target = (map.len() / 2).max(1);
        let keys: Vec<K> = map
            .iter()
            .take(drop_target)
            .map(|entry| entry.key().clone())
            .collect();
        for k in keys {
            map.remove(&k);
        }
    }
}

#[derive(Clone)]
struct TimedEntry<T> {
    value: T,
    expires_at: Instant,
}

impl<T> TimedEntry<T> {
    fn new(value: T, ttl: Duration) -> Self {
        Self {
            value,
            expires_at: Instant::now() + ttl,
        }
    }

    fn is_valid(&self) -> bool {
        Instant::now() < self.expires_at
    }
}

/// Bounded lock-free concurrent in-memory TTL cache for high-throughput webhook dispatching.
pub struct EngineCache {
    seen_updates: DashMap<String, Instant>,
    join_checks: DashMap<String, Instant>,
    group_admins: DashMap<String, TimedEntry<bool>>,
    flood_windows: DashMap<String, (u32, Instant)>,
    last_update_touch: DashMap<i64, Instant>,
    bot_nodes: DashMap<i64, TimedEntry<Vec<BotNode>>>,
    locks: DashMap<Option<i64>, TimedEntry<Vec<LockChannel>>>,
    text_rules: DashMap<(i64, String), TimedEntry<Vec<BotTextRule>>>,
    master_settings: DashMap<u8, TimedEntry<HashMap<String, String>>>,
    master_flows: DashMap<u8, TimedEntry<Vec<BotFlow>>>,
}

impl Default for EngineCache {
    fn default() -> Self {
        Self::new()
    }
}

impl EngineCache {
    pub fn new() -> Self {
        Self {
            seen_updates: DashMap::new(),
            join_checks: DashMap::new(),
            group_admins: DashMap::new(),
            flood_windows: DashMap::new(),
            last_update_touch: DashMap::new(),
            bot_nodes: DashMap::new(),
            locks: DashMap::new(),
            text_rules: DashMap::new(),
            master_settings: DashMap::new(),
            master_flows: DashMap::new(),
        }
    }

    /// Atomically checks if an update_id was already processed; returns `true` if NEW (first time).
    pub fn mark_update_new(&self, scope: &str, update_id: i64) -> bool {
        if update_id <= 0 {
            return true;
        }
        let now = Instant::now();
        enforce_cap(&self.seen_updates, MAX_SEEN_UPDATES, |exp| *exp > now);
        let key = format!("{scope}:{update_id}");
        let ttl = Duration::from_secs(24 * 3600);
        use dashmap::mapref::entry::Entry;
        match self.seen_updates.entry(key) {
            Entry::Occupied(mut occ) => {
                if *occ.get() > now {
                    false
                } else {
                    *occ.get_mut() = now + ttl;
                    true
                }
            }
            Entry::Vacant(vac) => {
                vac.insert(now + ttl);
                true
            }
        }
    }

    /// Roll back a `seen_updates` mark when webhook processing fails with a transient retriable error
    /// so Telegram's retry is NOT dropped as a duplicate.
    pub fn unmark_update_seen(&self, scope: &str, update_id: i64) {
        if update_id > 0 {
            let key = format!("{scope}:{update_id}");
            self.seen_updates.remove(&key);
        }
    }

    pub fn is_joined_cached(&self, scope: &str, channel: &str, user_id: i64) -> bool {
        let key = format!("{scope}|{channel}|{user_id}");
        if let Some(exp) = self.join_checks.get(&key) {
            if Instant::now() < *exp {
                return true;
            }
        }
        false
    }

    pub fn set_joined_cached(&self, scope: &str, channel: &str, user_id: i64, ttl_secs: u64) {
        let now = Instant::now();
        enforce_cap(&self.join_checks, MAX_JOIN_CHECKS, |exp| *exp > now);
        let key = format!("{scope}|{channel}|{user_id}");
        self.join_checks
            .insert(key, now + Duration::from_secs(ttl_secs));
    }

    pub fn get_group_admin(&self, bot_id: i64, chat_id: i64, user_id: i64) -> Option<bool> {
        let key = format!("{bot_id}:{chat_id}:{user_id}");
        self.group_admins
            .get(&key)
            .filter(|e| e.is_valid())
            .map(|e| e.value)
    }

    pub fn set_group_admin(&self, bot_id: i64, chat_id: i64, user_id: i64, is_admin: bool) {
        let now = Instant::now();
        enforce_cap(&self.group_admins, MAX_GROUP_ADMINS, |e| e.expires_at > now);
        let key = format!("{bot_id}:{chat_id}:{user_id}");
        self.group_admins
            .insert(key, TimedEntry::new(is_admin, Duration::from_secs(30)));
    }

    /// Lock-free fixed-window flood counter for child bots (does NOT extend expiry on normal pacing).
    pub fn record_flood_hit(&self, bot_id: i64, user_id: i64, window_secs: u64) -> u32 {
        let now = Instant::now();
        enforce_cap(&self.flood_windows, MAX_FLOOD_WINDOWS, |(_, exp)| {
            *exp > now
        });
        let key = format!("{bot_id}:{user_id}");
        let window = Duration::from_secs(window_secs.max(1));
        let mut entry = self.flood_windows.entry(key).or_insert((0, now + window));
        if now >= entry.1 {
            entry.0 = 1;
            entry.1 = now + window;
        } else {
            entry.0 = entry.0.saturating_add(1);
        }
        entry.0
    }

    /// Returns `true` if `managed_bots.last_update_at` should be persisted (debounced to once/60s).
    pub fn should_touch_last_update(&self, bot_id: i64) -> bool {
        let now = Instant::now();
        enforce_cap(&self.last_update_touch, MAX_LAST_UPDATE_TOUCH, |exp| {
            *exp > now
        });
        let interval = Duration::from_secs(60);
        use dashmap::mapref::entry::Entry;
        match self.last_update_touch.entry(bot_id) {
            Entry::Occupied(mut occ) => {
                if now >= *occ.get() {
                    *occ.get_mut() = now + interval;
                    true
                } else {
                    false
                }
            }
            Entry::Vacant(vac) => {
                vac.insert(now + interval);
                true
            }
        }
    }

    pub fn get_bot_nodes(&self, bot_id: i64) -> Option<Vec<BotNode>> {
        self.bot_nodes
            .get(&bot_id)
            .filter(|e| e.is_valid())
            .map(|e| e.value.clone())
    }

    pub fn set_bot_nodes(&self, bot_id: i64, nodes: Vec<BotNode>) {
        let now = Instant::now();
        enforce_cap(&self.bot_nodes, MAX_BOT_CACHES, |e| e.expires_at > now);
        self.bot_nodes
            .insert(bot_id, TimedEntry::new(nodes, Duration::from_secs(300)));
    }

    pub fn get_locks(&self, bot_id: Option<i64>) -> Option<Vec<LockChannel>> {
        self.locks
            .get(&bot_id)
            .filter(|e| e.is_valid())
            .map(|e| e.value.clone())
    }

    pub fn set_locks(&self, bot_id: Option<i64>, items: Vec<LockChannel>) {
        let now = Instant::now();
        enforce_cap(&self.locks, MAX_BOT_CACHES, |e| e.expires_at > now);
        self.locks
            .insert(bot_id, TimedEntry::new(items, Duration::from_secs(120)));
    }

    pub fn get_text_rules(&self, bot_id: i64, rule_type: &str) -> Option<Vec<BotTextRule>> {
        self.text_rules
            .get(&(bot_id, rule_type.to_string()))
            .filter(|e| e.is_valid())
            .map(|e| e.value.clone())
    }

    pub fn set_text_rules(&self, bot_id: i64, rule_type: &str, rules: Vec<BotTextRule>) {
        let now = Instant::now();
        enforce_cap(&self.text_rules, MAX_BOT_CACHES, |e| e.expires_at > now);
        self.text_rules.insert(
            (bot_id, rule_type.to_string()),
            TimedEntry::new(rules, Duration::from_secs(300)),
        );
    }

    pub fn get_master_settings(&self) -> Option<HashMap<String, String>> {
        self.master_settings
            .get(&0)
            .filter(|e| e.is_valid())
            .map(|e| e.value.clone())
    }

    pub fn set_master_settings(&self, map: HashMap<String, String>) {
        self.master_settings
            .insert(0, TimedEntry::new(map, Duration::from_secs(120)));
    }

    pub fn get_master_flows(&self) -> Option<Vec<BotFlow>> {
        self.master_flows
            .get(&0)
            .filter(|e| e.is_valid())
            .map(|e| e.value.clone())
    }

    pub fn set_master_flows(&self, flows: Vec<BotFlow>) {
        self.master_flows
            .insert(0, TimedEntry::new(flows, Duration::from_secs(120)));
    }

    pub fn invalidate_bot(&self, bot_id: i64) {
        self.bot_nodes.remove(&bot_id);
        self.locks.remove(&Some(bot_id));
        self.text_rules.retain(|(bid, _), _| *bid != bot_id);
        let join_prefix = format!("bot_{bot_id}|");
        self.join_checks.retain(|k, _| !k.starts_with(&join_prefix));
        let admin_prefix = format!("{bot_id}:");
        self.group_admins
            .retain(|k, _| !k.starts_with(&admin_prefix));
    }

    pub fn invalidate_master(&self) {
        self.master_settings.remove(&0);
        self.master_flows.remove(&0);
        self.locks.remove(&None);
        self.join_checks.retain(|k, _| !k.starts_with("master|"));
    }

    pub fn invalidate_locks(&self, bot_id: Option<i64>) {
        self.locks.remove(&bot_id);
        let prefix = match bot_id {
            Some(bid) => format!("bot_{bid}|"),
            None => "master|".to_string(),
        };
        self.join_checks.retain(|k, _| !k.starts_with(&prefix));
    }

    pub fn invalidate_all(&self) {
        self.bot_nodes.clear();
        self.locks.clear();
        self.text_rules.clear();
        self.master_settings.clear();
        self.master_flows.clear();
        self.join_checks.clear();
        self.group_admins.clear();
    }

    pub fn prune_expired(&self) {
        let now = Instant::now();
        self.seen_updates.retain(|_, exp| *exp > now);
        self.join_checks.retain(|_, exp| *exp > now);
        self.group_admins.retain(|_, e| e.expires_at > now);
        self.flood_windows.retain(|_, (_, exp)| *exp > now);
        self.last_update_touch.retain(|_, exp| *exp > now);
        self.bot_nodes.retain(|_, e| e.expires_at > now);
        self.locks.retain(|_, e| e.expires_at > now);
        self.text_rules.retain(|_, e| e.expires_at > now);
        self.master_settings.retain(|_, e| e.expires_at > now);
        self.master_flows.retain(|_, e| e.expires_at > now);
    }

    pub fn stats(&self) -> serde_json::Value {
        serde_json::json!({
            "seen_updates": self.seen_updates.len(),
            "join_checks": self.join_checks.len(),
            "group_admins": self.group_admins.len(),
            "flood_windows": self.flood_windows.len(),
            "last_update_touch": self.last_update_touch.len(),
            "bot_nodes_cached": self.bot_nodes.len(),
            "locks_cached": self.locks.len(),
            "text_rules_cached": self.text_rules.len(),
        })
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn enforce_cap_evicts_unexpired_entries_and_bounds_memory() {
        let map: DashMap<usize, Instant> = DashMap::new();
        let future = Instant::now() + Duration::from_secs(300);
        for i in 0..100 {
            enforce_cap(&map, 50, |exp| *exp > Instant::now());
            map.insert(i, future);
        }
        assert!(
            map.len() <= 50,
            "cache map exceeded cap: {} > 50",
            map.len()
        );
        assert!(
            !map.is_empty(),
            "secondary eviction should preserve hot entries rather than wiping everything"
        );
    }
}
