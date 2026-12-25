pub mod bots;
pub mod jobs;
pub mod master;
pub mod pool;

use std::sync::Arc;

use crate::cache::EngineCache;
use pool::Db;

/// Unified Repository Facade over the shared Laravel/Rust database.
#[derive(Clone)]
pub struct Repository {
    pub db: Db,
    pub cache: Arc<EngineCache>,
    pub app_key: Option<String>,
    pub previous_app_keys: Vec<String>,
}

impl Repository {
    pub fn new(db: Db, cache: Arc<EngineCache>, app_key: Option<String>) -> Self {
        Self {
            db,
            cache,
            app_key,
            previous_app_keys: Vec::new(),
        }
    }

    pub fn with_previous_keys(mut self, keys: Vec<String>) -> Self {
        self.previous_app_keys = keys;
        self
    }

    /// Returns a cloned repository bound to a scoped transaction `Db` while sharing cache.
    pub fn with_db(&self, db: Db) -> Self {
        Self {
            db,
            cache: self.cache.clone(),
            app_key: self.app_key.clone(),
            previous_app_keys: self.previous_app_keys.clone(),
        }
    }

    /// Returns a cloned repository bound to a scoped transaction `Db` with a fresh isolated cache
    /// (so `dry_run` simulations never pollute or observe stale live caches).
    pub fn with_db_isolated_cache(&self, db: Db) -> Self {
        Self {
            db,
            cache: Arc::new(EngineCache::new()),
            app_key: self.app_key.clone(),
            previous_app_keys: self.previous_app_keys.clone(),
        }
    }
}
