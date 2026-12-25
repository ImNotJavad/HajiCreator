use chrono::{DateTime, Datelike, NaiveDate, TimeZone, Timelike, Utc};
use chrono_tz::Asia::Tehran;

/// Pure algorithmic Gregorian -> Jalali conversion (matches PHP `JalaliDate`).
pub fn gregorian_to_jalali(gy: i32, gm: i32, gd: i32) -> (i32, i32, i32) {
    const GDM: [i32; 12] = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
    let gy2 = if gm > 2 { gy + 1 } else { gy };
    let mut days = 355666 + (365 * gy) + (gy2 + 3).div_euclid(4) - (gy2 + 99).div_euclid(100)
        + (gy2 + 399).div_euclid(400)
        + gd
        + GDM[(gm - 1).clamp(0, 11) as usize];

    let mut jy = -1595 + (33 * days.div_euclid(12053));
    days = days.rem_euclid(12053);
    jy += 4 * days.div_euclid(1461);
    days = days.rem_euclid(1461);

    if days > 365 {
        jy += (days - 1).div_euclid(365);
        days = (days - 1).rem_euclid(365);
    }

    let (jm, jd) = if days < 186 {
        (1 + days.div_euclid(31), 1 + days.rem_euclid(31))
    } else {
        (
            7 + (days - 186).div_euclid(30),
            1 + (days - 186).rem_euclid(30),
        )
    };

    (jy, jm, jd)
}

/// Pure algorithmic Jalali -> Gregorian `(gy, gm, gd)` with strict month/day validation.
pub fn jalali_to_gregorian(jy_in: i32, jm: i32, jd: i32) -> Option<(i32, i32, i32)> {
    if !(1..=12).contains(&jm) || !(1..=31).contains(&jd) || !(-1000..=5000).contains(&jy_in) {
        return None;
    }
    let max_day = match jm {
        1..=6 => 31,
        7..=12 => 30,
        _ => return None,
    };
    if jd > max_day {
        return None;
    }
    let jy = jy_in as i64 + 1595;
    let mut days: i64 = -355668
        + (365 * jy)
        + (jy.div_euclid(33) * 8)
        + (jy.rem_euclid(33) + 3).div_euclid(4)
        + jd as i64
        + if jm < 7 {
            (jm as i64 - 1) * 31
        } else {
            ((jm as i64 - 7) * 30) + 186
        };

    let mut gy = 400 * days.div_euclid(146097);
    days = days.rem_euclid(146097);
    if days > 36524 {
        days -= 1;
        gy += 100 * days.div_euclid(36524);
        days = days.rem_euclid(36524);
        if days >= 365 {
            days += 1;
        }
    }
    gy += 4 * days.div_euclid(1461);
    days = days.rem_euclid(1461);
    if days > 365 {
        gy += (days - 1).div_euclid(365);
        days = (days - 1).rem_euclid(365);
    }
    let mut gd = (days + 1) as i32;
    let feb = if (gy % 4 == 0 && gy % 100 != 0) || (gy % 400 == 0) {
        29
    } else {
        28
    };
    let sal_a = [0, 31, feb, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
    let mut gm = 0usize;
    while gm < 13 && gd > sal_a[gm] {
        gd -= sal_a[gm];
        gm += 1;
    }
    let out = (gy as i32, gm as i32, gd);
    // Exact roundtrip verification guarantees Esfand 30 is only accepted on genuine leap years
    if gregorian_to_jalali(out.0, out.1, out.2) != (jy_in, jm, jd) {
        return None;
    }
    Some(out)
}

pub fn today_tehran(now: DateTime<Utc>) -> String {
    let t = now.with_timezone(&Tehran);
    let (jy, jm, jd) = gregorian_to_jalali(t.year(), t.month() as i32, t.day() as i32);
    format!("{jy:04}/{jm:02}/{jd:02}")
}

pub fn today_gregorian_tehran(now: DateTime<Utc>) -> String {
    let t = now.with_timezone(&Tehran);
    format!("{:04}-{:02}-{:02}", t.year(), t.month(), t.day())
}

pub fn now_time_tehran(now: DateTime<Utc>) -> String {
    let t = now.with_timezone(&Tehran);
    format!("{:02}:{:02}:{:02}", t.hour(), t.minute(), t.second())
}

/// Normalize Persian (`۰-۹`) and Arabic (`٠-٩`) digits to ASCII `0-9`.
pub fn normalize_digits(input: &str) -> String {
    input
        .chars()
        .map(|c| match c {
            '۰' | '٠' => '0',
            '۱' | '١' => '1',
            '۲' | '٢' => '2',
            '۳' | '٣' => '3',
            '۴' | '٤' => '4',
            '۵' | '٥' => '5',
            '۶' | '٦' => '6',
            '۷' | '٧' => '7',
            '۸' | '٨' => '8',
            '۹' | '٩' => '9',
            other => other,
        })
        .collect()
}

#[derive(Debug, Clone)]
pub struct EidCountdown {
    pub target_jalali: String,
    pub days: i64,
    pub hours: i64,
    pub minutes: i64,
    pub seconds: i64,
}

pub fn eid_countdown(now: DateTime<Utc>) -> EidCountdown {
    let t = now.with_timezone(&Tehran);
    let (jy, _, _) = gregorian_to_jalali(t.year(), t.month() as i32, t.day() as i32);
    let next_year = jy + 1;
    let target_jalali = format!("{next_year:04}/01/01");

    let diff = if let Some((gy, gm, gd)) = jalali_to_gregorian(next_year, 1, 1) {
        if let Some(naive) =
            NaiveDate::from_ymd_opt(gy, gm as u32, gd as u32).and_then(|d| d.and_hms_opt(0, 0, 0))
        {
            if let Some(target) = Tehran.from_local_datetime(&naive).earliest() {
                (target.timestamp() - t.timestamp()).max(0)
            } else {
                0
            }
        } else {
            0
        }
    } else {
        0
    };

    EidCountdown {
        target_jalali,
        days: diff / 86400,
        hours: (diff % 86400) / 3600,
        minutes: (diff % 3600) / 60,
        seconds: diff % 60,
    }
}
