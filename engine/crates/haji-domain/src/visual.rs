use flate2::{write::ZlibEncoder, Compression};
use rand::Rng;
use std::io::Write;

const ALPHABET: &[u8] = b"23456789ABCDEFGHJKLMNPQRSTUVWXYZ";

pub fn generate_captcha_code(length: usize) -> String {
    let mut rng = rand::thread_rng();
    (0..length)
        .map(|_| ALPHABET[rng.gen_range(0..ALPHABET.len())] as char)
        .collect()
}

fn glyph(ch: char) -> [&'static str; 7] {
    match ch.to_ascii_uppercase() {
        '0' => [
            "01110", "10001", "10011", "10101", "11001", "10001", "01110",
        ],
        '1' => [
            "00100", "01100", "00100", "00100", "00100", "00100", "01110",
        ],
        '2' => [
            "01110", "10001", "00001", "00110", "01000", "10000", "11111",
        ],
        '3' => [
            "11110", "00001", "00001", "01110", "00001", "00001", "11110",
        ],
        '4' => [
            "00010", "00110", "01010", "10010", "11111", "00010", "00010",
        ],
        '5' => [
            "11111", "10000", "11110", "00001", "00001", "10001", "01110",
        ],
        '6' => [
            "01110", "10000", "11110", "10001", "10001", "10001", "01110",
        ],
        '7' => [
            "11111", "00001", "00010", "00100", "01000", "01000", "01000",
        ],
        '8' => [
            "01110", "10001", "10001", "01110", "10001", "10001", "01110",
        ],
        '9' => [
            "01110", "10001", "10001", "01111", "00001", "00010", "11100",
        ],
        'A' => [
            "01110", "10001", "10001", "11111", "10001", "10001", "10001",
        ],
        'B' => [
            "11110", "10001", "10001", "11110", "10001", "10001", "11110",
        ],
        'C' => [
            "01110", "10001", "10000", "10000", "10000", "10001", "01110",
        ],
        'D' => [
            "11110", "10001", "10001", "10001", "10001", "10001", "11110",
        ],
        'E' => [
            "11111", "10000", "10000", "11110", "10000", "10000", "11111",
        ],
        'F' => [
            "11111", "10000", "10000", "11110", "10000", "10000", "10000",
        ],
        'G' => [
            "01110", "10001", "10000", "10111", "10001", "10001", "01111",
        ],
        'H' => [
            "10001", "10001", "10001", "11111", "10001", "10001", "10001",
        ],
        'I' => [
            "01110", "00100", "00100", "00100", "00100", "00100", "01110",
        ],
        'J' => [
            "00111", "00010", "00010", "00010", "10010", "10010", "01100",
        ],
        'K' => [
            "10001", "10010", "10100", "11000", "10100", "10010", "10001",
        ],
        'L' => [
            "10000", "10000", "10000", "10000", "10000", "10000", "11111",
        ],
        'M' => [
            "10001", "11011", "10101", "10001", "10001", "10001", "10001",
        ],
        'N' => [
            "10001", "11001", "10101", "10011", "10001", "10001", "10001",
        ],
        'O' => [
            "01110", "10001", "10001", "10001", "10001", "10001", "01110",
        ],
        'P' => [
            "11110", "10001", "10001", "11110", "10000", "10000", "10000",
        ],
        'Q' => [
            "01110", "10001", "10001", "10001", "10101", "10010", "01101",
        ],
        'R' => [
            "11110", "10001", "10001", "11110", "10100", "10010", "10001",
        ],
        'S' => [
            "01111", "10000", "10000", "01110", "00001", "00001", "11110",
        ],
        'T' => [
            "11111", "00100", "00100", "00100", "00100", "00100", "00100",
        ],
        'U' => [
            "10001", "10001", "10001", "10001", "10001", "10001", "01110",
        ],
        'V' => [
            "10001", "10001", "10001", "10001", "10001", "01010", "00100",
        ],
        'W' => [
            "10001", "10001", "10001", "10001", "10101", "11011", "10001",
        ],
        'X' => [
            "10001", "10001", "01010", "00100", "01010", "10001", "10001",
        ],
        'Y' => [
            "10001", "10001", "01010", "00100", "00100", "00100", "00100",
        ],
        'Z' => [
            "11111", "00001", "00010", "00100", "01000", "10000", "11111",
        ],
        '-' => [
            "00000", "00000", "00000", "11111", "00000", "00000", "00000",
        ],
        '/' => [
            "00001", "00010", "00010", "00100", "01000", "01000", "10000",
        ],
        '.' => [
            "00000", "00000", "00000", "00000", "00000", "01100", "01100",
        ],
        ':' => [
            "00000", "01100", "01100", "00000", "01100", "01100", "00000",
        ],
        _ => [
            "00000", "00000", "00000", "00000", "00000", "00000", "00000",
        ],
    }
}

struct Canvas {
    w: usize,
    h: usize,
    pixels: Vec<u8>,
}

impl Canvas {
    fn new(w: usize, h: usize, bg: [u8; 3]) -> Self {
        let mut pixels = Vec::with_capacity(w * h * 3);
        for _ in 0..(w * h) {
            pixels.extend_from_slice(&bg);
        }
        Self { w, h, pixels }
    }

    fn set_pixel(&mut self, x: i32, y: i32, rgb: [u8; 3]) {
        if x < 0 || y < 0 || x as usize >= self.w || y as usize >= self.h {
            return;
        }
        let off = (y as usize * self.w + x as usize) * 3;
        self.pixels[off] = rgb[0];
        self.pixels[off + 1] = rgb[1];
        self.pixels[off + 2] = rgb[2];
    }

    fn fill_rect(&mut self, x1: i32, y1: i32, x2: i32, y2: i32, rgb: [u8; 3]) {
        let x1 = x1.max(0);
        let y1 = y1.max(0);
        let x2 = x2.min(self.w as i32 - 1);
        let y2 = y2.min(self.h as i32 - 1);
        for y in y1..=y2 {
            for x in x1..=x2 {
                self.set_pixel(x, y, rgb);
            }
        }
    }

    fn draw_line(&mut self, mut x0: i32, mut y0: i32, x1: i32, y1: i32, rgb: [u8; 3]) {
        let dx = (x1 - x0).abs();
        let sx = if x0 < x1 { 1 } else { -1 };
        let dy = -(y1 - y0).abs();
        let sy = if y0 < y1 { 1 } else { -1 };
        let mut err = dx + dy;
        loop {
            self.set_pixel(x0, y0, rgb);
            if x0 == x1 && y0 == y1 {
                break;
            }
            let e2 = 2 * err;
            if e2 >= dy {
                err += dy;
                x0 += sx;
            }
            if e2 <= dx {
                err += dx;
                y0 += sy;
            }
        }
    }

    fn draw_rect(&mut self, x1: i32, y1: i32, x2: i32, y2: i32, rgb: [u8; 3]) {
        self.draw_line(x1, y1, x2, y1, rgb);
        self.draw_line(x1, y2, x2, y2, rgb);
        self.draw_line(x1, y1, x1, y2, rgb);
        self.draw_line(x2, y1, x2, y2, rgb);
    }

    fn draw_char(&mut self, ch: char, x: i32, y: i32, scale: i32, rgb: [u8; 3]) {
        let g = glyph(ch);
        for (gy, row) in g.iter().enumerate() {
            for (gx, b) in row.bytes().enumerate() {
                if b == b'1' {
                    let px = x + gx as i32 * scale;
                    let py = y + gy as i32 * scale;
                    self.fill_rect(px, py, px + scale - 1, py + scale - 1, rgb);
                }
            }
        }
    }

    fn draw_text(&mut self, text: &str, x: i32, y: i32, scale: i32, rgb: [u8; 3]) {
        for (i, ch) in text.chars().enumerate() {
            self.draw_char(ch, x + i as i32 * 6 * scale, y, scale, rgb);
        }
    }

    fn encode_png(&self) -> Vec<u8> {
        let row_bytes = self.w * 3;
        let mut raw = Vec::with_capacity((row_bytes + 1) * self.h);
        for y in 0..self.h {
            raw.push(0u8);
            raw.extend_from_slice(&self.pixels[y * row_bytes..(y + 1) * row_bytes]);
        }

        let mut ihdr = Vec::with_capacity(13);
        ihdr.extend_from_slice(&(self.w as u32).to_be_bytes());
        ihdr.extend_from_slice(&(self.h as u32).to_be_bytes());
        ihdr.extend_from_slice(&[8, 2, 0, 0, 0]);

        let mut enc = ZlibEncoder::new(Vec::new(), Compression::default());
        enc.write_all(&raw).expect("zlib write to Vec cannot fail");
        let idat = enc.finish().expect("zlib finish on Vec cannot fail");

        let mut out = Vec::with_capacity(64 + idat.len());
        out.extend_from_slice(b"\x89PNG\r\n\x1a\n");
        write_chunk(&mut out, b"IHDR", &ihdr);
        write_chunk(&mut out, b"IDAT", &idat);
        write_chunk(&mut out, b"IEND", &[]);
        out
    }
}

fn write_chunk(out: &mut Vec<u8>, chunk_type: &[u8; 4], data: &[u8]) {
    out.extend_from_slice(&(data.len() as u32).to_be_bytes());
    out.extend_from_slice(chunk_type);
    out.extend_from_slice(data);
    let mut hasher = crc32fast::Hasher::new();
    hasher.update(chunk_type);
    hasher.update(data);
    out.extend_from_slice(&hasher.finalize().to_be_bytes());
}

pub fn render_captcha_png(code: &str, style: u8) -> Vec<u8> {
    let (w, h) = (240usize, 84usize);
    let (bg, fg, noise) = if style == 2 {
        ([15, 23, 42], [56, 189, 248], [51, 65, 85])
    } else {
        ([241, 245, 249], [79, 70, 229], [203, 213, 225])
    };

    let mut canvas = Canvas::new(w, h, bg);
    let mut rng = rand::thread_rng();

    for _ in 0..6 {
        let y1 = rng.gen_range(6..(h as i32 - 6));
        let y2 = rng.gen_range(6..(h as i32 - 6));
        canvas.draw_line(8, y1, w as i32 - 9, y2, noise);
    }
    for _ in 0..75 {
        canvas.set_pixel(
            rng.gen_range(0..w as i32),
            rng.gen_range(0..h as i32),
            noise,
        );
    }

    let clean: String = code
        .chars()
        .filter(|c| c.is_ascii_alphanumeric())
        .take(8)
        .map(|c| c.to_ascii_uppercase())
        .collect();
    let clean = if clean.is_empty() {
        "HAJI".to_string()
    } else {
        clean
    };

    let scale = if clean.len() > 6 { 3 } else { 4 };
    let char_step = 6 * scale + if clean.len() > 6 { 4 } else { 6 };
    let start_x = ((w as i32 - clean.len() as i32 * char_step) / 2).max(10);
    for (i, ch) in clean.chars().enumerate() {
        let y_off = 24 + rng.gen_range(-6..=6);
        canvas.draw_char(ch, start_x + i as i32 * char_step, y_off, scale, fg);
    }

    canvas.encode_png()
}

pub fn render_bar_chart_png(values: &[(&str, i64)], title: &str) -> Vec<u8> {
    let (w, h) = (500usize, 280usize);
    let (margin_x, margin_top, margin_bottom) = (34i32, 36i32, 38i32);
    let mut canvas = Canvas::new(w, h, [248, 250, 252]);
    let palette = [
        [79, 70, 229],
        [16, 185, 129],
        [14, 165, 233],
        [245, 158, 11],
    ];

    let title_clean: String = title.chars().take(26).collect::<String>().to_uppercase();
    canvas.draw_text(&title_clean, margin_x, 12, 2, [30, 41, 59]);
    canvas.draw_rect(
        margin_x,
        margin_top,
        w as i32 - margin_x,
        h as i32 - margin_bottom,
        [203, 213, 225],
    );

    let plot_h = h as i32 - margin_top - margin_bottom;
    let plot_w = w as i32 - 2 * margin_x;

    for i in 1..=4 {
        let gy = margin_top + (plot_h * i) / 5;
        canvas.draw_line(
            margin_x + 1,
            gy,
            w as i32 - margin_x - 1,
            gy,
            [226, 232, 240],
        );
    }

    if values.is_empty() {
        canvas.draw_text(
            "NO DATA",
            w as i32 / 2 - 42,
            h as i32 / 2 - 6,
            2,
            [100, 116, 139],
        );
        return canvas.encode_png();
    }

    let items: &[(&str, i64)] = if values.len() > 24 {
        &values[..24]
    } else {
        values
    };
    let max_val = items
        .iter()
        .map(|(_, v)| (*v).max(0))
        .max()
        .unwrap_or(1)
        .max(1);
    let slot_w = (plot_w / items.len().max(1) as i32).max(14);
    let bar_w = ((slot_w as f64 * 0.62) as i32).clamp(8, 38);

    for (idx, (label, raw_val)) in items.iter().enumerate() {
        let val = (*raw_val).max(0);
        let bar_h = (((val as f64) / (max_val as f64)) * (plot_h - 18) as f64).round() as i32;
        let x1 = margin_x + (idx as i32 * slot_w) + (slot_w - bar_w) / 2;
        let y2 = h as i32 - margin_bottom - 1;
        let y1 = (y2 - bar_h).max(margin_top + 4);
        canvas.fill_rect(x1, y1, x1 + bar_w, y2, palette[idx % palette.len()]);
        canvas.draw_text(
            &val.to_string(),
            x1,
            (y1 - 12).max(margin_top + 2),
            1,
            [30, 41, 59],
        );
        let lbl: String = label
            .chars()
            .rev()
            .take(5)
            .collect::<String>()
            .chars()
            .rev()
            .collect::<String>()
            .to_uppercase();
        canvas.draw_text(&lbl, x1, h as i32 - margin_bottom + 8, 1, [100, 116, 139]);
    }

    canvas.encode_png()
}
