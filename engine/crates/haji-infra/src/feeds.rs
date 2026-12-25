use std::io;
use std::net::{IpAddr, SocketAddr};
use std::sync::{Arc, OnceLock};
use std::time::Duration;

use haji_domain::text::strip_tags;
use quick_xml::events::Event;
use quick_xml::Reader;
use regex::Regex;
use reqwest::dns::{Addrs, Name, Resolve, Resolving};
use serde_json::Value;
use url::Url;

const MAX_FEED_BODY_BYTES: usize = 1_048_576; // 1 MiB hard cap against OOM / gzip bombs
const MAX_SAFE_REDIRECTS: usize = 3;

#[derive(Debug, Clone)]
pub struct RssItem {
    pub title: String,
    pub link: String,
}

#[derive(Debug, Clone)]
pub struct ChannelSearchHit {
    pub excerpt: String,
    pub url: String,
}

#[derive(Debug, Default)]
struct SafeDnsResolver;

impl Resolve for SafeDnsResolver {
    fn resolve(&self, name: Name) -> Resolving {
        let host = name.as_str().trim_end_matches('.').to_ascii_lowercase();
        Box::pin(async move {
            if host.is_empty()
                || host == "localhost"
                || host.ends_with(".localhost")
                || host.ends_with(".local")
                || host.ends_with(".internal")
            {
                return Err(Box::new(io::Error::new(
                    io::ErrorKind::PermissionDenied,
                    "blocked non-public host",
                ))
                    as Box<dyn std::error::Error + Send + Sync>);
            }

            let resolved: Vec<SocketAddr> = tokio::net::lookup_host((host.as_str(), 0))
                .await
                .map_err(|e| Box::new(e) as Box<dyn std::error::Error + Send + Sync>)?
                .collect();

            if resolved.is_empty() {
                return Err(Box::new(io::Error::new(
                    io::ErrorKind::NotFound,
                    "empty DNS resolution",
                ))
                    as Box<dyn std::error::Error + Send + Sync>);
            }

            for addr in &resolved {
                if !FeedClient::is_public_ip(addr.ip()) {
                    return Err(Box::new(io::Error::new(
                        io::ErrorKind::PermissionDenied,
                        format!("blocked non-public IP {}", addr.ip()),
                    ))
                        as Box<dyn std::error::Error + Send + Sync>);
                }
            }

            let addrs: Addrs = Box::new(resolved.into_iter());
            Ok(addrs)
        })
    }
}

#[derive(Clone)]
pub struct FeedClient {
    http: Option<reqwest::Client>,
}

impl Default for FeedClient {
    fn default() -> Self {
        Self::new()
    }
}

impl FeedClient {
    /// Fail-closed SSRF-safe HTTP client builder: NEVER falls back to an unhardened default `reqwest::Client`.
    pub fn new() -> Self {
        let http = reqwest::Client::builder()
            .dns_resolver(Arc::new(SafeDnsResolver))
            .connect_timeout(Duration::from_secs(3))
            .timeout(Duration::from_secs(8))
            .redirect(reqwest::redirect::Policy::none())
            .build()
            .ok();
        Self { http }
    }

    async fn get_safe_with_redirects(
        &self,
        initial_url: &str,
        query: Option<&[(&str, &str)]>,
    ) -> Result<reqwest::Response, String> {
        let Some(client) = self.http.as_ref() else {
            return Err("کلاینت امن دریافت اطلاعات در دسترس نیست.".to_string());
        };

        let mut current =
            Url::parse(initial_url.trim()).map_err(|_| "آدرس خارجی نامعتبر است.".to_string())?;

        for hop in 0..=MAX_SAFE_REDIRECTS {
            if !self.is_safe_public_url(current.as_str()).await {
                return Err("آدرس خارجی نامعتبر یا غیرمجاز است.".to_string());
            }

            let mut req = client.get(current.as_str());
            if hop == 0 {
                if let Some(q) = query {
                    req = req.query(q);
                }
            }

            let resp = req
                .send()
                .await
                .map_err(|_| "عدم دسترسی موقت به سرور خارجی.".to_string())?;

            if matches!(resp.status().as_u16(), 301..=303 | 307 | 308) {
                if hop == MAX_SAFE_REDIRECTS {
                    return Err("تعداد ریدایرکت‌های سرور خارجی بیش از حد مجاز است.".to_string());
                }
                let Some(loc) = resp
                    .headers()
                    .get(reqwest::header::LOCATION)
                    .and_then(|v| v.to_str().ok())
                    .map(str::trim)
                    .filter(|s| !s.is_empty())
                else {
                    return Err("ریدایرکت نامعتبر از سرور خارجی.".to_string());
                };
                current = current
                    .join(loc)
                    .map_err(|_| "آدرس ریدایرکت نامعتبر است.".to_string())?;
                continue;
            }

            return Ok(resp);
        }

        Err("تعداد ریدایرکت‌های سرور خارجی بیش از حد مجاز است.".to_string())
    }

    pub fn is_public_ip(ip: IpAddr) -> bool {
        match ip {
            IpAddr::V4(v4) => {
                let oct = v4.octets();
                !(v4.is_private()
                    || v4.is_loopback()
                    || v4.is_link_local()
                    || v4.is_broadcast()
                    || v4.is_documentation()
                    || v4.is_unspecified()
                    || v4.is_multicast()
                    || (oct[0] == 100 && (oct[1] & 0b1100_0000) == 64) // CGNAT 100.64.0.0/10
                    || oct[0] == 0                                      // 0.0.0.0/8
                    || (oct[0] == 192 && oct[1] == 0 && oct[2] == 0)    // IETF Protocol 192.0.0.0/24
                    || (oct[0] == 192 && oct[1] == 88 && oct[2] == 99)  // 6to4 relay 192.88.99.0/24
                    || (oct[0] == 198 && (oct[1] & 0xfe) == 18)         // Benchmark 198.18.0.0/15
                    || oct[0] >= 240) // Reserved 240.0.0.0/4
            }
            IpAddr::V6(v6) => {
                if let Some(v4) = v6.to_ipv4_mapped().or_else(|| v6.to_ipv4()) {
                    return Self::is_public_ip(IpAddr::V4(v4));
                }
                let seg = v6.segments();
                !(v6.is_loopback()
                    || v6.is_unspecified()
                    || v6.is_multicast()
                    || (seg[0] & 0xfe00) == 0xfc00          // Unique Local fc00::/7
                    || (seg[0] & 0xffc0) == 0xfe80          // Link-Local fe80::/10
                    || (seg[0] & 0xffc0) == 0xfec0          // Site-Local fec0::/10
                    || (seg[0] == 0x0064 && seg[1] == 0xff9b) // NAT64 64:ff9b::/96
                    || (seg[0] == 0x0100 && seg[1] == 0x0000) // Discard 100::/64
                    || (seg[0] == 0x2001 && seg[1] == 0x0db8) // Documentation 2001:db8::/32
                    || (seg[0] == 0x2001 && seg[1] == 0x0000) // Teredo 2001::/32
                    || seg[0] == 0x2002) // 6to4 2002::/16
            }
        }
    }

    /// SSRF-hardened URL validator (fail-closed on DNS failure, IPv4-mapped IPv6, special ranges, ports).
    pub async fn is_safe_public_url(&self, raw_url: &str) -> bool {
        let Ok(parsed) = Url::parse(raw_url.trim()) else {
            return false;
        };
        if !matches!(parsed.scheme(), "http" | "https") {
            return false;
        }
        if !parsed.username().is_empty() || parsed.password().is_some() {
            return false;
        }
        if let Some(port) = parsed.port() {
            if !matches!(port, 80 | 443) {
                return false;
            }
        }
        let Some(host) = parsed.host_str() else {
            return false;
        };
        let host_clean = host
            .trim_matches(|c| c == '[' || c == ']')
            .trim_end_matches('.')
            .to_lowercase();
        if host_clean.is_empty()
            || host_clean == "localhost"
            || host_clean.ends_with(".localhost")
            || host_clean.ends_with(".local")
            || host_clean.ends_with(".internal")
        {
            return false;
        }
        if let Ok(ip) = host_clean.parse::<IpAddr>() {
            return Self::is_public_ip(ip);
        }

        let port = parsed.port_or_known_default().unwrap_or(80);
        let result = match tokio::net::lookup_host((host_clean.as_str(), port)).await {
            Ok(addrs) => {
                let mut found = false;
                let mut all_public = true;
                for addr in addrs {
                    found = true;
                    if !Self::is_public_ip(addr.ip()) {
                        all_public = false;
                        break;
                    }
                }
                found && all_public
            }
            Err(_) => false, // Fail-closed on DNS error
        };
        result
    }

    async fn read_bounded_text(
        mut resp: reqwest::Response,
        max_bytes: usize,
    ) -> Result<String, String> {
        let mut buf = Vec::with_capacity(8192);
        while let Some(chunk) = resp
            .chunk()
            .await
            .map_err(|_| "خطا در خواندن پاسخ سرور خارجی.".to_string())?
        {
            let remaining = max_bytes.saturating_sub(buf.len());
            if remaining == 0 {
                break;
            }
            let take = chunk.len().min(remaining);
            buf.extend_from_slice(&chunk[..take]);
            if buf.len() >= max_bytes {
                break;
            }
        }
        Ok(String::from_utf8_lossy(&buf).into_owned())
    }

    pub async fn fetch_rss_summary(&self, url: &str, limit: usize) -> Result<Vec<RssItem>, String> {
        let resp = self.get_safe_with_redirects(url, None).await.map_err(|e| {
            if e.contains("غیرمجاز") || e.contains("نامعتبر") {
                "آدرس RSS نامعتبر یا غیرمجاز است.".to_string()
            } else {
                e
            }
        })?;
        if !resp.status().is_success() {
            return Err(format!(
                "خطا در دریافت فید RSS (کد {}).",
                resp.status().as_u16()
            ));
        }
        let xml_body = Self::read_bounded_text(resp, MAX_FEED_BODY_BYTES).await?;
        Ok(parse_rss_xml(&xml_body, limit))
    }

    pub async fn fetch_api_text(&self, url: &str) -> Result<String, String> {
        let resp = self.get_safe_with_redirects(url, None).await.map_err(|e| {
            if e.contains("غیرمجاز") || e.contains("نامعتبر") {
                "آدرس API نامعتبر یا غیرمجاز است.".to_string()
            } else {
                e
            }
        })?;
        if !resp.status().is_success() {
            return Err(format!(
                "پاسخ ناموفق از وب‌سرویس (کد {}).",
                resp.status().as_u16()
            ));
        }
        let raw = Self::read_bounded_text(resp, MAX_FEED_BODY_BYTES).await?;
        let body = if let Ok(v) = serde_json::from_str::<Value>(&raw) {
            if let Some(s) = v.get("result").and_then(Value::as_str) {
                s.to_string()
            } else if let Some(s) = v.get("message").and_then(Value::as_str) {
                s.to_string()
            } else if let Some(s) = v.get("data").and_then(Value::as_str) {
                s.to_string()
            } else {
                serde_json::to_string_pretty(&v).unwrap_or(raw)
            }
        } else {
            strip_tags(&raw).trim().to_string()
        };

        Ok(body.chars().take(1800).collect())
    }

    pub async fn search_telegram_channel(
        &self,
        channel: &str,
        query: &str,
    ) -> Result<Vec<ChannelSearchHit>, String> {
        static CH_RE: OnceLock<Regex> = OnceLock::new();
        static LINK_RE: OnceLock<Regex> = OnceLock::new();
        static TEXT_RE: OnceLock<Regex> = OnceLock::new();

        let ch_re = CH_RE.get_or_init(|| Regex::new(r"^[A-Za-z0-9_]{3,64}$").unwrap());
        let clean_ch = channel.trim().trim_start_matches('@');
        let clean_q = query.trim();
        if !ch_re.is_match(clean_ch) || clean_q.is_empty() {
            return Err("نام کاربری کانال و عبارت جستجو باید معتبر باشند.".to_string());
        }

        let resp = self
            .get_safe_with_redirects(
                &format!("https://t.me/s/{clean_ch}"),
                Some(&[("q", clean_q)]),
            )
            .await
            .map_err(|_| "خطا در اتصال به صفحه عمومی تلگرام.".to_string())?;

        if !resp.status().is_success() {
            return Err("دریافت صفحه عمومی کانال ناموفق بود.".to_string());
        }
        let html = Self::read_bounded_text(resp, MAX_FEED_BODY_BYTES).await?;

        let link_re = LINK_RE.get_or_init(|| {
            Regex::new(r#"<a class="tgme_widget_message_date" href="https://t\.me/([^/]+)/(\d+)""#)
                .unwrap()
        });
        let text_re = TEXT_RE.get_or_init(|| {
            Regex::new(r#"(?s)<div class="tgme_widget_message_text[^"]*"[^>]*>(.*?)</div>"#)
                .unwrap()
        });

        // Parse per message wrapper block so media-only posts don't misalign excerpts with URLs
        let mut results: Vec<ChannelSearchHit> = Vec::new();
        for block in html.split("tgme_widget_message_wrap").skip(1) {
            let Some(lcap) = link_re.captures(block) else {
                continue;
            };
            let msg_id = &lcap[2];
            let excerpt = text_re
                .captures(block)
                .map(|c| strip_tags(&c[1]).trim().chars().take(180).collect())
                .unwrap_or_default();
            results.push(ChannelSearchHit {
                excerpt,
                url: format!("https://t.me/{clean_ch}/{msg_id}"),
            });
        }

        results.reverse();
        if results.is_empty() {
            return Err("نتیجه‌ای در این کانال یافت نشد.".to_string());
        }
        Ok(results)
    }
}

fn parse_rss_xml(xml: &str, limit: usize) -> Vec<RssItem> {
    let mut reader = Reader::from_str(xml);
    let mut items = Vec::new();
    let mut in_item = false;
    let mut current_tag = String::new();
    let mut title = String::new();
    let mut link = String::new();

    loop {
        match reader.read_event() {
            Ok(Event::Start(ref e)) => {
                let name = String::from_utf8_lossy(e.name().as_ref()).to_lowercase();
                if name == "item" || name == "entry" {
                    in_item = true;
                    title.clear();
                    link.clear();
                } else if in_item {
                    current_tag = name.clone();
                    if name == "link" {
                        for attr in e.attributes().flatten() {
                            if attr.key.as_ref() == b"href" {
                                if let Ok(v) = attr.unescape_value() {
                                    link = v.trim().to_string();
                                }
                            }
                        }
                    }
                }
            }
            Ok(Event::Empty(ref e)) => {
                if in_item {
                    let name = String::from_utf8_lossy(e.name().as_ref()).to_lowercase();
                    if name == "link" {
                        for attr in e.attributes().flatten() {
                            if attr.key.as_ref() == b"href" {
                                if let Ok(v) = attr.unescape_value() {
                                    link = v.trim().to_string();
                                }
                            }
                        }
                    }
                }
            }
            Ok(Event::Text(e)) => {
                if in_item {
                    let text = e
                        .unescape()
                        .map(|c| c.into_owned())
                        .unwrap_or_else(|_| String::from_utf8_lossy(e.as_ref()).into_owned());
                    if current_tag == "title" {
                        title.push_str(&text);
                    } else if current_tag == "link" && link.is_empty() {
                        link.push_str(text.trim());
                    }
                }
            }
            Ok(Event::CData(e)) => {
                if in_item {
                    let text = String::from_utf8_lossy(e.as_ref()).to_string();
                    if current_tag == "title" {
                        title.push_str(&text);
                    } else if current_tag == "link" && link.is_empty() {
                        link.push_str(text.trim());
                    }
                }
            }
            Ok(Event::End(ref e)) => {
                let name = String::from_utf8_lossy(e.name().as_ref()).to_lowercase();
                if (name == "item" || name == "entry") && in_item {
                    in_item = false;
                    let clean_title = strip_tags(&title).trim().to_string();
                    let clean_link = link.trim().to_string();
                    let safe_link = if clean_link.starts_with("https://")
                        || clean_link.starts_with("http://")
                    {
                        clean_link
                    } else {
                        String::new()
                    };
                    items.push(RssItem {
                        title: if clean_title.is_empty() {
                            "بدون عنوان".to_string()
                        } else {
                            clean_title
                        },
                        link: safe_link,
                    });
                    if items.len() >= limit {
                        break;
                    }
                } else {
                    current_tag.clear();
                }
            }
            Ok(Event::Eof) | Err(_) => break,
            _ => {}
        }
    }
    items
}
