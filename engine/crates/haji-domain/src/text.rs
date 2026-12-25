use crate::jalali::normalize_digits;
use regex::Regex;
use std::sync::OnceLock;

/// Escape HTML entities identical to PHP `htmlspecialchars($v, ENT_QUOTES, 'UTF-8')`.
pub fn escape_html(value: &str) -> String {
    let mut out = String::with_capacity(value.len());
    for ch in value.chars() {
        match ch {
            '&' => out.push_str("&amp;"),
            '<' => out.push_str("&lt;"),
            '>' => out.push_str("&gt;"),
            '"' => out.push_str("&quot;"),
            '\'' => out.push_str("&#039;"),
            c => out.push(c),
        }
    }
    out
}

/// Truncate UTF-8 HTML text safely for Telegram HTML parse_mode:
/// strips trailing incomplete `<tag` / `&entity` fragments and closes open tags in LIFO order.
pub fn truncate_html_safe(text: &str, max_length: usize) -> String {
    let char_count = text.chars().count();
    if char_count <= max_length {
        return text.to_string();
    }
    if max_length == 0 {
        return String::new();
    }
    if max_length <= 10 {
        let plain = strip_tags(text);
        let take = max_length.saturating_sub(1);
        let mut s: String = plain.chars().take(take).collect();
        s.push('…');
        return s;
    }

    static TRAILING_TAG: OnceLock<Regex> = OnceLock::new();
    static TRAILING_ENT: OnceLock<Regex> = OnceLock::new();
    static HTML_TAG: OnceLock<Regex> = OnceLock::new();

    let re_tag = TRAILING_TAG.get_or_init(|| Regex::new(r"<[^>]*$").unwrap());
    let re_ent = TRAILING_ENT.get_or_init(|| Regex::new(r"&[a-zA-Z0-9#]*$").unwrap());
    let re_html = HTML_TAG.get_or_init(|| {
        Regex::new(r"(?i)<(/?)(b|strong|i|em|u|ins|s|strike|del|code|pre|a|blockquote|tg-spoiler|tg-emoji|span)(?:\s+[^>]*)?>").unwrap()
    });

    let mut reserve = (max_length / 5).clamp(10, 64);
    loop {
        let take_len = max_length.saturating_sub(reserve).max(1);
        let mut slice: String = text.chars().take(take_len).collect();
        slice = re_tag.replace(&slice, "").into_owned();
        slice = re_ent.replace(&slice, "").into_owned();

        let mut open: Vec<String> = Vec::new();
        for cap in re_html.captures_iter(&slice) {
            let is_closing = &cap[1] == "/";
            let tag = cap[2].to_lowercase();
            if is_closing {
                if let Some(pos) = open.iter().rposition(|t| t == &tag) {
                    open.truncate(pos);
                }
            } else {
                open.push(tag);
            }
        }

        let closing: String = open
            .into_iter()
            .rev()
            .map(|tag| format!("</{tag}>"))
            .collect();
        let candidate = format!("{}{}\n…", slice.trim_end(), closing);
        if candidate.chars().count() <= max_length || take_len == 1 {
            return candidate;
        }
        let excess = candidate.chars().count().saturating_sub(max_length);
        reserve = reserve.saturating_add(excess.max(8));
        if reserve >= max_length {
            let plain = strip_tags(text);
            let mut fallback: String = plain.chars().take(max_length.saturating_sub(1)).collect();
            fallback.push('…');
            return fallback;
        }
    }
}

pub fn strip_legacy_prefix<'a>(payload: &'a str, prefixes: &[String]) -> &'a str {
    for prefix in prefixes {
        if !prefix.is_empty() {
            if let Some(stripped) = payload.strip_prefix(prefix.as_str()) {
                return stripped;
            }
        }
    }
    payload
}

pub fn number_format(val: i64) -> String {
    let neg = val < 0;
    let digits = val.unsigned_abs().to_string();
    let mut out = String::with_capacity(digits.len() + digits.len() / 3 + 1);
    if neg {
        out.push('-');
    }
    let len = digits.len();
    for (idx, ch) in digits.chars().enumerate() {
        if idx > 0 && (len - idx) % 3 == 0 {
            out.push(',');
        }
        out.push(ch);
    }
    out
}

pub fn strip_tags(input: &str) -> String {
    static RE: OnceLock<Regex> = OnceLock::new();
    let re = RE.get_or_init(|| Regex::new(r"</?[a-zA-Z][^>]*>").unwrap());
    re.replace_all(input, "").into_owned()
}

pub fn case_insensitive_contains(haystack: &str, needle: &str) -> bool {
    if needle.is_empty() {
        return false;
    }
    haystack.to_lowercase().contains(&needle.to_lowercase())
}

pub fn replace_case_insensitive(text: &str, pattern: &str, replacement: &str) -> String {
    if pattern.is_empty() {
        return text.to_string();
    }
    match Regex::new(&format!("(?i){}", regex::escape(pattern))) {
        Ok(re) => re
            .replace_all(text, regex::NoExpand(replacement))
            .into_owned(),
        Err(_) => text.to_string(),
    }
}

#[derive(Debug, Clone)]
pub struct MeliCodeResult {
    pub valid: bool,
    pub normalized: String,
    pub message: String,
}

pub fn validate_meli_code(input: &str) -> MeliCodeResult {
    let digits: String = normalize_digits(input)
        .chars()
        .filter(|c| c.is_ascii_digit())
        .collect();

    if digits.len() != 10 || digits.chars().all(|c| c == digits.chars().next().unwrap()) {
        return MeliCodeResult {
            valid: false,
            normalized: digits,
            message: "❌ کد ملی نامعتبر است (باید ۱۰ رقم معتبر و غیرتکراری باشد).".to_string(),
        };
    }

    let bytes = digits.as_bytes();
    let mut sum: i32 = 0;
    for (i, &b) in bytes.iter().enumerate().take(9) {
        sum += ((b - b'0') as i32) * (10 - i as i32);
    }
    let rem = sum % 11;
    let check = (bytes[9] - b'0') as i32;
    let valid = (rem < 2 && check == rem) || (rem >= 2 && check == 11 - rem);

    MeliCodeResult {
        valid,
        normalized: digits,
        message: if valid {
            "✅ کد ملی از نظر الگوریتم کنترلی کاملاً معتبر است.".to_string()
        } else {
            "❌ رقم کنترلی کد ملی صحیح نیست.".to_string()
        },
    }
}

pub fn stylize_font(input: &str) -> Vec<(&'static str, String)> {
    let clean: String = input.trim().chars().take(60).collect();
    if clean.is_empty() {
        return Vec::new();
    }

    fn map_alpha(s: &str, upper_base: u32, lower_base: u32) -> String {
        s.chars()
            .map(|c| match c {
                'A'..='Z' => char::from_u32(upper_base + (c as u32 - 'A' as u32)).unwrap_or(c),
                'a'..='z' => char::from_u32(lower_base + (c as u32 - 'a' as u32)).unwrap_or(c),
                other => other,
            })
            .collect()
    }

    vec![
        ("Bold Serif", map_alpha(&clean, 0x1D400, 0x1D41A)),
        ("Script", map_alpha(&clean, 0x1D4D0, 0x1D4EA)),
        ("Monospace", map_alpha(&clean, 0x1D670, 0x1D68A)),
        ("Circled", map_alpha(&clean, 0x24B6, 0x24D0)),
        ("Framed", format!("『 {clean} 』")),
        ("Starred", format!("★·.·´¯`·.·★ {clean} ★·.·´¯`·.·★")),
    ]
}

pub fn finglish_to_persian(input: &str) -> String {
    let lower = input.trim().to_lowercase();
    let bytes = lower.as_bytes();
    let mut out = String::with_capacity(lower.len() * 2);
    let mut i = 0;
    while i < bytes.len() {
        if i + 2 <= bytes.len() {
            let mapped = match &bytes[i..i + 2] {
                b"sh" => Some("ش"),
                b"ch" => Some("چ"),
                b"kh" => Some("خ"),
                b"zh" => Some("ژ"),
                b"gh" => Some("ق"),
                b"ph" => Some("ف"),
                b"aa" => Some("آ"),
                b"oo" | b"ou" => Some("و"),
                b"ee" => Some("ی"),
                _ => None,
            };
            if let Some(m) = mapped {
                out.push_str(m);
                i += 2;
                continue;
            }
        }
        let Some(ch) = lower[i..].chars().next() else {
            break;
        };
        let clen = ch.len_utf8();
        match ch {
            'a' => out.push('ا'),
            'b' => out.push('ب'),
            'p' => out.push('پ'),
            't' => out.push('ت'),
            's' | 'c' => out.push('س'),
            'j' => out.push('ج'),
            'h' => out.push('ه'),
            'd' => out.push('د'),
            'r' => out.push('ر'),
            'z' => out.push('ز'),
            'f' => out.push('ف'),
            'k' => out.push('ک'),
            'g' => out.push('گ'),
            'l' => out.push('ل'),
            'm' => out.push('م'),
            'n' => out.push('ن'),
            'v' | 'w' | 'o' | 'u' => out.push('و'),
            'y' | 'i' => out.push('ی'),
            'e' => out.push('ه'),
            'q' => out.push('ق'),
            other => out.push(other),
        }
        i += clen;
    }
    out
}
