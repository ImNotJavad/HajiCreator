use std::str::FromStr;
use std::sync::atomic::{AtomicU64, Ordering};
use std::sync::{Arc, OnceLock};
use std::time::Duration;

use chrono::{DateTime, NaiveDate, NaiveDateTime, Utc};
use haji_domain::error::{DomainError, DomainResult};
use regex::Regex;
use serde_json::Value;
use sqlx::mysql::{MySqlConnectOptions, MySqlPoolOptions, MySqlRow};
use sqlx::postgres::{PgConnectOptions, PgPoolOptions, PgRow};
use sqlx::sqlite::{SqliteConnectOptions, SqliteJournalMode, SqlitePoolOptions, SqliteRow};
use sqlx::{MySql, MySqlPool, PgPool, Postgres, Row, Sqlite, SqlitePool, Transaction};
use tokio::sync::Mutex;
use tracing::warn;

#[derive(Debug, Clone)]
pub enum DbArg {
    I64(i64),
    OptI64(Option<i64>),
    Bool(bool),
    Str(String),
    OptStr(Option<String>),
    Date(NaiveDate),
    DateTime(DateTime<Utc>),
    OptDateTime(Option<DateTime<Utc>>),
}

impl From<i64> for DbArg {
    fn from(v: i64) -> Self {
        Self::I64(v)
    }
}
impl From<Option<i64>> for DbArg {
    fn from(v: Option<i64>) -> Self {
        Self::OptI64(v)
    }
}
impl From<bool> for DbArg {
    fn from(v: bool) -> Self {
        Self::Bool(v)
    }
}
impl From<String> for DbArg {
    fn from(v: String) -> Self {
        Self::Str(v)
    }
}
impl From<&str> for DbArg {
    fn from(v: &str) -> Self {
        Self::Str(v.to_string())
    }
}
impl From<Option<String>> for DbArg {
    fn from(v: Option<String>) -> Self {
        Self::OptStr(v)
    }
}
impl From<Option<&str>> for DbArg {
    fn from(v: Option<&str>) -> Self {
        Self::OptStr(v.map(ToString::to_string))
    }
}
impl From<NaiveDate> for DbArg {
    fn from(v: NaiveDate) -> Self {
        Self::Date(v)
    }
}
impl From<DateTime<Utc>> for DbArg {
    fn from(v: DateTime<Utc>) -> Self {
        Self::DateTime(v)
    }
}
impl From<Option<DateTime<Utc>>> for DbArg {
    fn from(v: Option<DateTime<Utc>>) -> Self {
        Self::OptDateTime(v)
    }
}

pub enum DbRow {
    Sqlite(SqliteRow),
    MySql(MySqlRow),
    Postgres(PgRow),
}

fn sanitize_db_err(e: &dyn std::fmt::Display) -> String {
    static CRED_RE: OnceLock<Regex> = OnceLock::new();
    let re = CRED_RE
        .get_or_init(|| Regex::new(r"(?i)(mysql|mariadb|postgres|postgresql)://[^@\s]+@").unwrap());
    re.replace_all(&e.to_string(), "$1://[REDACTED]@")
        .into_owned()
}

fn parse_timestamp_str(s: &str) -> Option<DateTime<Utc>> {
    let trimmed = s.trim();
    if trimmed.is_empty() {
        return None;
    }
    if let Ok(dt) = DateTime::parse_from_rfc3339(trimmed) {
        return Some(dt.with_timezone(&Utc));
    }
    for fmt in [
        "%Y-%m-%d %H:%M:%S%.f",
        "%Y-%m-%d %H:%M:%S",
        "%Y-%m-%dT%H:%M:%S%.f",
        "%Y-%m-%dT%H:%M:%S",
    ] {
        if let Ok(naive) = NaiveDateTime::parse_from_str(trimmed, fmt) {
            return Some(DateTime::<Utc>::from_naive_utc_and_offset(naive, Utc));
        }
    }
    None
}

impl DbRow {
    pub fn get_i64(&self, col: &str) -> i64 {
        self.get_opt_i64(col).unwrap_or(0)
    }

    pub fn get_opt_i64(&self, col: &str) -> Option<i64> {
        match self {
            DbRow::Sqlite(r) => r
                .try_get::<Option<i64>, _>(col)
                .ok()
                .flatten()
                .or_else(|| {
                    r.try_get::<Option<i32>, _>(col)
                        .ok()
                        .flatten()
                        .map(i64::from)
                })
                .or_else(|| {
                    r.try_get::<Option<i16>, _>(col)
                        .ok()
                        .flatten()
                        .map(i64::from)
                })
                .or_else(|| {
                    r.try_get::<Option<i8>, _>(col)
                        .ok()
                        .flatten()
                        .map(i64::from)
                })
                .or_else(|| {
                    r.try_get::<Option<String>, _>(col)
                        .ok()
                        .flatten()
                        .and_then(|s| s.trim().parse::<i64>().ok())
                }),
            DbRow::MySql(r) => r
                .try_get::<Option<i64>, _>(col)
                .ok()
                .flatten()
                .or_else(|| {
                    r.try_get::<Option<u64>, _>(col)
                        .ok()
                        .flatten()
                        .map(|v| v as i64)
                })
                .or_else(|| {
                    r.try_get::<Option<i32>, _>(col)
                        .ok()
                        .flatten()
                        .map(i64::from)
                })
                .or_else(|| {
                    r.try_get::<Option<u32>, _>(col)
                        .ok()
                        .flatten()
                        .map(i64::from)
                })
                .or_else(|| {
                    r.try_get::<Option<i16>, _>(col)
                        .ok()
                        .flatten()
                        .map(i64::from)
                })
                .or_else(|| {
                    r.try_get::<Option<u16>, _>(col)
                        .ok()
                        .flatten()
                        .map(i64::from)
                })
                .or_else(|| {
                    r.try_get::<Option<i8>, _>(col)
                        .ok()
                        .flatten()
                        .map(i64::from)
                })
                .or_else(|| {
                    r.try_get::<Option<u8>, _>(col)
                        .ok()
                        .flatten()
                        .map(i64::from)
                })
                .or_else(|| {
                    r.try_get::<Option<String>, _>(col)
                        .ok()
                        .flatten()
                        .and_then(|s| s.trim().split('.').next()?.parse::<i64>().ok())
                }),
            DbRow::Postgres(r) => r
                .try_get::<Option<i64>, _>(col)
                .ok()
                .flatten()
                .or_else(|| {
                    r.try_get::<Option<i32>, _>(col)
                        .ok()
                        .flatten()
                        .map(i64::from)
                })
                .or_else(|| {
                    r.try_get::<Option<i16>, _>(col)
                        .ok()
                        .flatten()
                        .map(i64::from)
                })
                .or_else(|| {
                    r.try_get::<Option<String>, _>(col)
                        .ok()
                        .flatten()
                        .and_then(|s| s.trim().split('.').next()?.parse::<i64>().ok())
                }),
        }
    }

    pub fn get_str(&self, col: &str) -> String {
        self.get_opt_str(col).unwrap_or_default()
    }

    pub fn get_opt_str(&self, col: &str) -> Option<String> {
        match self {
            DbRow::Sqlite(r) => r.try_get::<Option<String>, _>(col).ok().flatten(),
            DbRow::MySql(r) => r.try_get::<Option<String>, _>(col).ok().flatten(),
            DbRow::Postgres(r) => r.try_get::<Option<String>, _>(col).ok().flatten(),
        }
    }

    pub fn get_bool(&self, col: &str) -> bool {
        match self {
            DbRow::Sqlite(r) => r
                .try_get::<Option<bool>, _>(col)
                .ok()
                .flatten()
                .unwrap_or_else(|| self.get_i64(col) != 0),
            DbRow::MySql(r) => r
                .try_get::<Option<bool>, _>(col)
                .ok()
                .flatten()
                .or_else(|| {
                    r.try_get::<Option<i8>, _>(col)
                        .ok()
                        .flatten()
                        .map(|v| v != 0)
                })
                .or_else(|| {
                    r.try_get::<Option<u8>, _>(col)
                        .ok()
                        .flatten()
                        .map(|v| v != 0)
                })
                .unwrap_or_else(|| self.get_i64(col) != 0),
            DbRow::Postgres(r) => r
                .try_get::<Option<bool>, _>(col)
                .ok()
                .flatten()
                .unwrap_or_else(|| self.get_i64(col) != 0),
        }
    }

    pub fn get_opt_datetime(&self, col: &str) -> Option<DateTime<Utc>> {
        match self {
            DbRow::Sqlite(r) => r
                .try_get::<Option<DateTime<Utc>>, _>(col)
                .ok()
                .flatten()
                .or_else(|| {
                    r.try_get::<Option<NaiveDateTime>, _>(col)
                        .ok()
                        .flatten()
                        .map(|n| DateTime::<Utc>::from_naive_utc_and_offset(n, Utc))
                })
                .or_else(|| self.get_opt_str(col).and_then(|s| parse_timestamp_str(&s))),
            DbRow::MySql(r) => r
                .try_get::<Option<DateTime<Utc>>, _>(col)
                .ok()
                .flatten()
                .or_else(|| {
                    r.try_get::<Option<NaiveDateTime>, _>(col)
                        .ok()
                        .flatten()
                        .map(|n| DateTime::<Utc>::from_naive_utc_and_offset(n, Utc))
                })
                .or_else(|| self.get_opt_str(col).and_then(|s| parse_timestamp_str(&s))),
            DbRow::Postgres(r) => r
                .try_get::<Option<DateTime<Utc>>, _>(col)
                .ok()
                .flatten()
                .or_else(|| {
                    r.try_get::<Option<NaiveDateTime>, _>(col)
                        .ok()
                        .flatten()
                        .map(|n| DateTime::<Utc>::from_naive_utc_and_offset(n, Utc))
                })
                .or_else(|| self.get_opt_str(col).and_then(|s| parse_timestamp_str(&s))),
        }
    }

    pub fn get_opt_json(&self, col: &str) -> Option<Value> {
        match self {
            DbRow::Sqlite(_) => self
                .get_opt_str(col)
                .and_then(|s| serde_json::from_str(&s).ok()),
            DbRow::MySql(r) => r
                .try_get::<Option<Value>, _>(col)
                .ok()
                .flatten()
                .or_else(|| {
                    self.get_opt_str(col)
                        .and_then(|s| serde_json::from_str(&s).ok())
                }),
            DbRow::Postgres(r) => r
                .try_get::<Option<Value>, _>(col)
                .ok()
                .flatten()
                .or_else(|| {
                    self.get_opt_str(col)
                        .and_then(|s| serde_json::from_str(&s).ok())
                }),
        }
    }
}

pub enum DbTx {
    Sqlite(Transaction<'static, Sqlite>),
    MySql(Transaction<'static, MySql>),
    Postgres(Transaction<'static, Postgres>),
}

static SAVEPOINT_SEQ: AtomicU64 = AtomicU64::new(1);

/// Unified multi-database connection pool & transaction executor supporting SQLite, MySQL/MariaDB, and PostgreSQL.
#[derive(Clone)]
pub enum Db {
    Sqlite(SqlitePool),
    MySql(MySqlPool),
    Postgres(PgPool),
    Tx {
        driver: &'static str,
        tx: Arc<Mutex<Option<DbTx>>>,
        savepoint: Option<String>,
    },
}

impl Db {
    pub async fn connect(database_url: &str) -> DomainResult<Self> {
        let trimmed = database_url.trim();
        let max_conns: u32 = std::env::var("DB_MAX_CONNECTIONS")
            .ok()
            .and_then(|v| v.parse().ok())
            .unwrap_or(32)
            .clamp(2, 200);

        if trimmed.starts_with("mysql://") || trimmed.starts_with("mariadb://") {
            let url = trimmed.replacen("mariadb://", "mysql://", 1);
            let opts = MySqlConnectOptions::from_str(&url)
                .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
            let pool = MySqlPoolOptions::new()
                .max_connections(max_conns)
                .acquire_timeout(Duration::from_secs(10))
                .idle_timeout(Duration::from_secs(300))
                .max_lifetime(Duration::from_secs(1800))
                .connect_with(opts)
                .await
                .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
            Ok(Db::MySql(pool))
        } else if trimmed.starts_with("postgres://") || trimmed.starts_with("postgresql://") {
            let opts = PgConnectOptions::from_str(trimmed)
                .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
            let pool = PgPoolOptions::new()
                .max_connections(max_conns)
                .acquire_timeout(Duration::from_secs(10))
                .idle_timeout(Duration::from_secs(300))
                .max_lifetime(Duration::from_secs(1800))
                .connect_with(opts)
                .await
                .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
            Ok(Db::Postgres(pool))
        } else {
            let url = if trimmed.starts_with("sqlite:") {
                trimmed.to_string()
            } else {
                format!("sqlite://{trimmed}")
            };
            let is_memory = url.contains(":memory:");
            let mut opts = SqliteConnectOptions::from_str(&url)
                .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?
                .create_if_missing(true)
                .busy_timeout(Duration::from_secs(5));
            if !is_memory {
                opts = opts.journal_mode(SqliteJournalMode::Wal);
            }
            let sqlite_conns = if is_memory { 1 } else { max_conns.min(16) };
            let pool = SqlitePoolOptions::new()
                .max_connections(sqlite_conns)
                .idle_timeout(if is_memory {
                    None
                } else {
                    Some(Duration::from_secs(300))
                })
                .connect_with(opts)
                .await
                .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
            Ok(Db::Sqlite(pool))
        }
    }

    /// Start an isolated transaction wrapped as a `Db` so all `Repository` methods participate atomically.
    /// Nested calls inside an active `Db::Tx` automatically create a SQL `SAVEPOINT` so inner rollbacks
    /// (and PostgreSQL error recovery) work safely without aborting the enclosing transaction.
    pub async fn begin_scoped(&self) -> DomainResult<Self> {
        match self {
            Db::Sqlite(pool) => {
                let tx = pool
                    .begin()
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(Db::Tx {
                    driver: "sqlite",
                    tx: Arc::new(Mutex::new(Some(DbTx::Sqlite(tx)))),
                    savepoint: None,
                })
            }
            Db::MySql(pool) => {
                let tx = pool
                    .begin()
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(Db::Tx {
                    driver: "mysql",
                    tx: Arc::new(Mutex::new(Some(DbTx::MySql(tx)))),
                    savepoint: None,
                })
            }
            Db::Postgres(pool) => {
                let tx = pool
                    .begin()
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(Db::Tx {
                    driver: "pgsql",
                    tx: Arc::new(Mutex::new(Some(DbTx::Postgres(tx)))),
                    savepoint: None,
                })
            }
            // Already inside a scoped transaction: open a real SQL SAVEPOINT for nested isolation
            Db::Tx { driver, tx, .. } => {
                let sp_name = format!("haji_sp_{}", SAVEPOINT_SEQ.fetch_add(1, Ordering::Relaxed));
                let nested = Db::Tx {
                    driver,
                    tx: tx.clone(),
                    savepoint: Some(sp_name.clone()),
                };
                nested
                    .execute(&format!("SAVEPOINT {sp_name}"), vec![])
                    .await?;
                Ok(nested)
            }
        }
    }

    pub async fn commit_scoped(&self) -> DomainResult<()> {
        if let Db::Tx { tx, savepoint, .. } = self {
            if let Some(sp) = savepoint {
                self.execute(&format!("RELEASE SAVEPOINT {sp}"), vec![])
                    .await?;
                return Ok(());
            }
            let inner = tx.lock().await.take();
            if let Some(t) = inner {
                match t {
                    DbTx::Sqlite(t) => t.commit().await,
                    DbTx::MySql(t) => t.commit().await,
                    DbTx::Postgres(t) => t.commit().await,
                }
                .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
            }
        }
        Ok(())
    }

    pub async fn rollback_scoped(&self) -> DomainResult<()> {
        if let Db::Tx { tx, savepoint, .. } = self {
            if let Some(sp) = savepoint {
                self.execute(&format!("ROLLBACK TO SAVEPOINT {sp}"), vec![])
                    .await?;
                let _ = self
                    .execute(&format!("RELEASE SAVEPOINT {sp}"), vec![])
                    .await;
                return Ok(());
            }
            let inner = tx.lock().await.take();
            if let Some(t) = inner {
                match t {
                    DbTx::Sqlite(t) => t.rollback().await,
                    DbTx::MySql(t) => t.rollback().await,
                    DbTx::Postgres(t) => t.rollback().await,
                }
                .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
            }
        }
        Ok(())
    }

    pub fn is_in_transaction(&self) -> bool {
        matches!(self, Db::Tx { .. })
    }

    pub fn driver_name(&self) -> &'static str {
        match self {
            Db::Sqlite(_) => "sqlite",
            Db::MySql(_) => "mysql",
            Db::Postgres(_) => "pgsql",
            Db::Tx { driver, .. } => driver,
        }
    }

    pub fn is_postgres(&self) -> bool {
        self.driver_name() == "pgsql"
    }

    pub fn is_mysql(&self) -> bool {
        self.driver_name() == "mysql"
    }

    /// Safe `key` column identifier across SQLite, MySQL 8 (default sql_mode), and PostgreSQL.
    pub fn key_col(&self) -> &'static str {
        if self.is_mysql() {
            "`key`"
        } else {
            "\"key\""
        }
    }

    /// Driver-aware `CAST(COALESCE(SUM(col), 0) AS ...)` so MySQL DECIMAL / PG NUMERIC decode cleanly as i64.
    pub fn cast_sum_expr(&self, col: &str) -> String {
        if self.is_mysql() {
            format!("CAST(COALESCE(SUM({col}), 0) AS SIGNED)")
        } else {
            format!("CAST(COALESCE(SUM({col}), 0) AS BIGINT)")
        }
    }

    /// Case-insensitive LIKE operator (`ILIKE` on PostgreSQL, `LIKE` on SQLite/MySQL).
    pub fn like_op(&self) -> &'static str {
        if self.is_postgres() {
            "ILIKE"
        } else {
            "LIKE"
        }
    }

    pub fn pool_stats(&self) -> Value {
        match self {
            Db::Sqlite(p) => {
                serde_json::json!({ "driver": "sqlite", "size": p.size(), "idle": p.num_idle() })
            }
            Db::MySql(p) => {
                serde_json::json!({ "driver": "mysql", "size": p.size(), "idle": p.num_idle() })
            }
            Db::Postgres(p) => {
                serde_json::json!({ "driver": "pgsql", "size": p.size(), "idle": p.num_idle() })
            }
            Db::Tx { driver, .. } => {
                serde_json::json!({ "driver": driver, "in_transaction": true })
            }
        }
    }

    pub async fn ping(&self) -> DomainResult<()> {
        let _ = self.fetch_optional("SELECT 1 AS ok", vec![]).await?;
        Ok(())
    }

    pub async fn fetch_all(&self, sql: &str, args: Vec<DbArg>) -> DomainResult<Vec<DbRow>> {
        match self {
            Db::Sqlite(pool) => {
                let mut q = sqlx::query(sql);
                for a in args {
                    q = bind_sqlite(q, a);
                }
                let rows = q
                    .fetch_all(pool)
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(rows.into_iter().map(DbRow::Sqlite).collect())
            }
            Db::MySql(pool) => {
                let mut q = sqlx::query(sql);
                for a in args {
                    q = bind_mysql(q, a);
                }
                let rows = q
                    .fetch_all(pool)
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(rows.into_iter().map(DbRow::MySql).collect())
            }
            Db::Postgres(pool) => {
                let pg_sql = rewrite_placeholders_pg(sql);
                let mut q = sqlx::query(&pg_sql);
                for a in args {
                    q = bind_pg(q, a);
                }
                let rows = q
                    .fetch_all(pool)
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(rows.into_iter().map(DbRow::Postgres).collect())
            }
            Db::Tx { tx, .. } => {
                let mut guard = tx.lock().await;
                let Some(inner) = guard.as_mut() else {
                    return Err(DomainError::Database("transaction already finished".into()));
                };
                match inner {
                    DbTx::Sqlite(t) => {
                        let mut q = sqlx::query(sql);
                        for a in args {
                            q = bind_sqlite(q, a);
                        }
                        let rows = q
                            .fetch_all(&mut **t)
                            .await
                            .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                        Ok(rows.into_iter().map(DbRow::Sqlite).collect())
                    }
                    DbTx::MySql(t) => {
                        let mut q = sqlx::query(sql);
                        for a in args {
                            q = bind_mysql(q, a);
                        }
                        let rows = q
                            .fetch_all(&mut **t)
                            .await
                            .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                        Ok(rows.into_iter().map(DbRow::MySql).collect())
                    }
                    DbTx::Postgres(t) => {
                        let pg_sql = rewrite_placeholders_pg(sql);
                        let mut q = sqlx::query(&pg_sql);
                        for a in args {
                            q = bind_pg(q, a);
                        }
                        let rows = q
                            .fetch_all(&mut **t)
                            .await
                            .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                        Ok(rows.into_iter().map(DbRow::Postgres).collect())
                    }
                }
            }
        }
    }

    pub async fn fetch_optional(&self, sql: &str, args: Vec<DbArg>) -> DomainResult<Option<DbRow>> {
        match self {
            Db::Sqlite(pool) => {
                let mut q = sqlx::query(sql);
                for a in args {
                    q = bind_sqlite(q, a);
                }
                let row = q
                    .fetch_optional(pool)
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(row.map(DbRow::Sqlite))
            }
            Db::MySql(pool) => {
                let mut q = sqlx::query(sql);
                for a in args {
                    q = bind_mysql(q, a);
                }
                let row = q
                    .fetch_optional(pool)
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(row.map(DbRow::MySql))
            }
            Db::Postgres(pool) => {
                let pg_sql = rewrite_placeholders_pg(sql);
                let mut q = sqlx::query(&pg_sql);
                for a in args {
                    q = bind_pg(q, a);
                }
                let row = q
                    .fetch_optional(pool)
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(row.map(DbRow::Postgres))
            }
            Db::Tx { tx, .. } => {
                let mut guard = tx.lock().await;
                let Some(inner) = guard.as_mut() else {
                    return Err(DomainError::Database("transaction already finished".into()));
                };
                match inner {
                    DbTx::Sqlite(t) => {
                        let mut q = sqlx::query(sql);
                        for a in args {
                            q = bind_sqlite(q, a);
                        }
                        let row = q
                            .fetch_optional(&mut **t)
                            .await
                            .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                        Ok(row.map(DbRow::Sqlite))
                    }
                    DbTx::MySql(t) => {
                        let mut q = sqlx::query(sql);
                        for a in args {
                            q = bind_mysql(q, a);
                        }
                        let row = q
                            .fetch_optional(&mut **t)
                            .await
                            .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                        Ok(row.map(DbRow::MySql))
                    }
                    DbTx::Postgres(t) => {
                        let pg_sql = rewrite_placeholders_pg(sql);
                        let mut q = sqlx::query(&pg_sql);
                        for a in args {
                            q = bind_pg(q, a);
                        }
                        let row = q
                            .fetch_optional(&mut **t)
                            .await
                            .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                        Ok(row.map(DbRow::Postgres))
                    }
                }
            }
        }
    }

    pub async fn execute(&self, sql: &str, args: Vec<DbArg>) -> DomainResult<u64> {
        match self {
            Db::Sqlite(pool) => {
                let mut q = sqlx::query(sql);
                for a in args {
                    q = bind_sqlite(q, a);
                }
                let res = q
                    .execute(pool)
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(res.rows_affected())
            }
            Db::MySql(pool) => {
                let mut q = sqlx::query(sql);
                for a in args {
                    q = bind_mysql(q, a);
                }
                let res = q
                    .execute(pool)
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(res.rows_affected())
            }
            Db::Postgres(pool) => {
                let pg_sql = rewrite_placeholders_pg(sql);
                let mut q = sqlx::query(&pg_sql);
                for a in args {
                    q = bind_pg(q, a);
                }
                let res = q
                    .execute(pool)
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(res.rows_affected())
            }
            Db::Tx { tx, .. } => {
                let mut guard = tx.lock().await;
                let Some(inner) = guard.as_mut() else {
                    return Err(DomainError::Database("transaction already finished".into()));
                };
                match inner {
                    DbTx::Sqlite(t) => {
                        let mut q = sqlx::query(sql);
                        for a in args {
                            q = bind_sqlite(q, a);
                        }
                        let res = q
                            .execute(&mut **t)
                            .await
                            .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                        Ok(res.rows_affected())
                    }
                    DbTx::MySql(t) => {
                        let mut q = sqlx::query(sql);
                        for a in args {
                            q = bind_mysql(q, a);
                        }
                        let res = q
                            .execute(&mut **t)
                            .await
                            .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                        Ok(res.rows_affected())
                    }
                    DbTx::Postgres(t) => {
                        let pg_sql = rewrite_placeholders_pg(sql);
                        let mut q = sqlx::query(&pg_sql);
                        for a in args {
                            q = bind_pg(q, a);
                        }
                        let res = q
                            .execute(&mut **t)
                            .await
                            .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                        Ok(res.rows_affected())
                    }
                }
            }
        }
    }

    pub async fn insert_returning_id(&self, sql: &str, args: Vec<DbArg>) -> DomainResult<i64> {
        match self {
            Db::Sqlite(pool) => {
                let mut q = sqlx::query(sql);
                for a in args {
                    q = bind_sqlite(q, a);
                }
                let res = q
                    .execute(pool)
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(res.last_insert_rowid())
            }
            Db::MySql(pool) => {
                let mut q = sqlx::query(sql);
                for a in args {
                    q = bind_mysql(q, a);
                }
                let res = q
                    .execute(pool)
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(res.last_insert_id() as i64)
            }
            Db::Postgres(pool) => {
                let pg_sql = format!("{} RETURNING id", rewrite_placeholders_pg(sql));
                let mut q = sqlx::query(&pg_sql);
                for a in args {
                    q = bind_pg(q, a);
                }
                let row = q
                    .fetch_one(pool)
                    .await
                    .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                Ok(DbRow::Postgres(row).get_i64("id"))
            }
            Db::Tx { tx, .. } => {
                let mut guard = tx.lock().await;
                let Some(inner) = guard.as_mut() else {
                    return Err(DomainError::Database("transaction already finished".into()));
                };
                match inner {
                    DbTx::Sqlite(t) => {
                        let mut q = sqlx::query(sql);
                        for a in args {
                            q = bind_sqlite(q, a);
                        }
                        let res = q
                            .execute(&mut **t)
                            .await
                            .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                        Ok(res.last_insert_rowid())
                    }
                    DbTx::MySql(t) => {
                        let mut q = sqlx::query(sql);
                        for a in args {
                            q = bind_mysql(q, a);
                        }
                        let res = q
                            .execute(&mut **t)
                            .await
                            .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                        Ok(res.last_insert_id() as i64)
                    }
                    DbTx::Postgres(t) => {
                        let pg_sql = format!("{} RETURNING id", rewrite_placeholders_pg(sql));
                        let mut q = sqlx::query(&pg_sql);
                        for a in args {
                            q = bind_pg(q, a);
                        }
                        let row = q
                            .fetch_one(&mut **t)
                            .await
                            .map_err(|e| DomainError::Database(sanitize_db_err(&e)))?;
                        Ok(DbRow::Postgres(row).get_i64("id"))
                    }
                }
            }
        }
    }
}

pub fn is_unique_violation(err: &DomainError) -> bool {
    let msg = err.to_string().to_ascii_lowercase();
    msg.contains("unique constraint")
        || msg.contains("duplicate entry")
        || msg.contains("duplicate key")
        || msg.contains("23505")
        || msg.contains("1062")
}

pub fn log_db_warn(context: &str, err: &DomainError) {
    warn!(ctx = context, err = %err, "Database operation failed");
}

fn fmt_ts(dt: DateTime<Utc>) -> String {
    dt.format("%Y-%m-%d %H:%M:%S").to_string()
}

fn bind_sqlite<'a>(
    q: sqlx::query::Query<'a, sqlx::Sqlite, sqlx::sqlite::SqliteArguments<'a>>,
    arg: DbArg,
) -> sqlx::query::Query<'a, sqlx::Sqlite, sqlx::sqlite::SqliteArguments<'a>> {
    match arg {
        DbArg::I64(v) => q.bind(v),
        DbArg::OptI64(v) => q.bind(v),
        DbArg::Bool(v) => q.bind(if v { 1i64 } else { 0i64 }),
        DbArg::Str(v) => q.bind(v),
        DbArg::OptStr(v) => q.bind(v),
        DbArg::Date(v) => q.bind(v.format("%Y-%m-%d").to_string()),
        DbArg::DateTime(v) => q.bind(fmt_ts(v)),
        DbArg::OptDateTime(v) => q.bind(v.map(fmt_ts)),
    }
}

fn bind_mysql<'a>(
    q: sqlx::query::Query<'a, sqlx::MySql, sqlx::mysql::MySqlArguments>,
    arg: DbArg,
) -> sqlx::query::Query<'a, sqlx::MySql, sqlx::mysql::MySqlArguments> {
    match arg {
        DbArg::I64(v) => q.bind(v),
        DbArg::OptI64(v) => q.bind(v),
        DbArg::Bool(v) => q.bind(if v { 1i8 } else { 0i8 }),
        DbArg::Str(v) => q.bind(v),
        DbArg::OptStr(v) => q.bind(v),
        DbArg::Date(v) => q.bind(v),
        DbArg::DateTime(v) => q.bind(v.naive_utc()),
        DbArg::OptDateTime(v) => q.bind(v.map(|d| d.naive_utc())),
    }
}

fn bind_pg<'a>(
    q: sqlx::query::Query<'a, sqlx::Postgres, sqlx::postgres::PgArguments>,
    arg: DbArg,
) -> sqlx::query::Query<'a, sqlx::Postgres, sqlx::postgres::PgArguments> {
    match arg {
        DbArg::I64(v) => q.bind(v),
        DbArg::OptI64(v) => q.bind(v),
        DbArg::Bool(v) => q.bind(v),
        DbArg::Str(v) => q.bind(v),
        DbArg::OptStr(v) => q.bind(v),
        DbArg::Date(v) => q.bind(v),
        DbArg::DateTime(v) => q.bind(v.naive_utc()),
        DbArg::OptDateTime(v) => q.bind(v.map(|d| d.naive_utc())),
    }
}

/// Rewrite `?` positional placeholders to PostgreSQL `$1, $2, ...`, respecting single-quoted strings,
/// doubled quotes (`''`), `--` line comments, and `/* ... */` block comments.
pub fn rewrite_placeholders_pg(sql: &str) -> String {
    let mut out = String::with_capacity(sql.len() + 16);
    let chars: Vec<char> = sql.chars().collect();
    let len = chars.len();
    let mut i = 0usize;
    let mut idx = 1usize;
    let mut in_single = false;
    let mut in_line_comment = false;
    let mut in_block_comment = false;

    while i < len {
        let c = chars[i];
        if in_line_comment {
            out.push(c);
            if c == '\n' {
                in_line_comment = false;
            }
            i += 1;
            continue;
        }
        if in_block_comment {
            out.push(c);
            if c == '*' && i + 1 < len && chars[i + 1] == '/' {
                out.push('/');
                in_block_comment = false;
                i += 2;
                continue;
            }
            i += 1;
            continue;
        }
        if in_single {
            out.push(c);
            if c == '\'' {
                if i + 1 < len && chars[i + 1] == '\'' {
                    out.push('\'');
                    i += 2;
                    continue;
                }
                in_single = false;
            }
            i += 1;
            continue;
        }

        if c == '\'' {
            in_single = true;
            out.push(c);
        } else if c == '-' && i + 1 < len && chars[i + 1] == '-' {
            in_line_comment = true;
            out.push('-');
            out.push('-');
            i += 2;
            continue;
        } else if c == '/' && i + 1 < len && chars[i + 1] == '*' {
            in_block_comment = true;
            out.push('/');
            out.push('*');
            i += 2;
            continue;
        } else if c == '?' {
            out.push('$');
            out.push_str(&idx.to_string());
            idx += 1;
        } else {
            out.push(c);
        }
        i += 1;
    }
    out
}
