<?php

namespace App\Services;

class VisualMediaService
{
    /** @var array<string, array<int, string>> */
    private const FONT_5X7 = [
        '0' => ['01110', '10001', '10011', '10101', '11001', '10001', '01110'],
        '1' => ['00100', '01100', '00100', '00100', '00100', '00100', '01110'],
        '2' => ['01110', '10001', '00001', '00110', '01000', '10000', '11111'],
        '3' => ['11110', '00001', '00001', '01110', '00001', '00001', '11110'],
        '4' => ['00010', '00110', '01010', '10010', '11111', '00010', '00010'],
        '5' => ['11111', '10000', '11110', '00001', '00001', '10001', '01110'],
        '6' => ['01110', '10000', '11110', '10001', '10001', '10001', '01110'],
        '7' => ['11111', '00001', '00010', '00100', '01000', '01000', '01000'],
        '8' => ['01110', '10001', '10001', '01110', '10001', '10001', '01110'],
        '9' => ['01110', '10001', '10001', '01111', '00001', '00010', '11100'],
        'A' => ['01110', '10001', '10001', '11111', '10001', '10001', '10001'],
        'B' => ['11110', '10001', '10001', '11110', '10001', '10001', '11110'],
        'C' => ['01110', '10001', '10000', '10000', '10000', '10001', '01110'],
        'D' => ['11110', '10001', '10001', '10001', '10001', '10001', '11110'],
        'E' => ['11111', '10000', '10000', '11110', '10000', '10000', '11111'],
        'F' => ['11111', '10000', '10000', '11110', '10000', '10000', '10000'],
        'G' => ['01110', '10001', '10000', '10111', '10001', '10001', '01111'],
        'H' => ['10001', '10001', '10001', '11111', '10001', '10001', '10001'],
        'I' => ['01110', '00100', '00100', '00100', '00100', '00100', '01110'],
        'J' => ['00111', '00010', '00010', '00010', '10010', '10010', '01100'],
        'K' => ['10001', '10010', '10100', '11000', '10100', '10010', '10001'],
        'L' => ['10000', '10000', '10000', '10000', '10000', '10000', '11111'],
        'M' => ['10001', '11011', '10101', '10001', '10001', '10001', '10001'],
        'N' => ['10001', '11001', '10101', '10011', '10001', '10001', '10001'],
        'O' => ['01110', '10001', '10001', '10001', '10001', '10001', '01110'],
        'P' => ['11110', '10001', '10001', '11110', '10000', '10000', '10000'],
        'Q' => ['01110', '10001', '10001', '10001', '10101', '10010', '01101'],
        'R' => ['11110', '10001', '10001', '11110', '10100', '10010', '10001'],
        'S' => ['01111', '10000', '10000', '01110', '00001', '00001', '11110'],
        'T' => ['11111', '00100', '00100', '00100', '00100', '00100', '00100'],
        'U' => ['10001', '10001', '10001', '10001', '10001', '10001', '01110'],
        'V' => ['10001', '10001', '10001', '10001', '10001', '01010', '00100'],
        'W' => ['10001', '10001', '10001', '10001', '10101', '11011', '10001'],
        'X' => ['10001', '10001', '01010', '00100', '01010', '10001', '10001'],
        'Y' => ['10001', '10001', '01010', '00100', '00100', '00100', '00100'],
        'Z' => ['11111', '00001', '00010', '00100', '01000', '10000', '11111'],
        '-' => ['00000', '00000', '00000', '11111', '00000', '00000', '00000'],
        '/' => ['00001', '00010', '00010', '00100', '01000', '01000', '10000'],
        '.' => ['00000', '00000', '00000', '00000', '00000', '01100', '01100'],
        ':' => ['00000', '01100', '01100', '00000', '01100', '01100', '00000'],
        ' ' => ['00000', '00000', '00000', '00000', '00000', '00000', '00000'],
    ];

    public function generateCaptchaCode(int $length = 5): string
    {
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $max = strlen($alphabet) - 1;
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= $alphabet[random_int(0, $max)];
        }

        return $code;
    }

    /**
     * تولید تصویر PNG کپچا بدون وابستگی اجباری به ext-gd (جایگزین captha.php).
     */
    public function renderCaptchaPng(string $code, int $style = 1): string
    {
        $w = 240;
        $h = 84;
        $bg = $style === 2 ? [15, 23, 42] : [241, 245, 249];
        $fg = $style === 2 ? [56, 189, 248] : [79, 70, 229];
        $noiseColor = $style === 2 ? [51, 65, 85] : [203, 213, 225];

        $canvas = $this->createCanvas($w, $h, $bg);

        for ($line = 0; $line < 6; $line++) {
            $y1 = random_int(6, $h - 7);
            $y2 = random_int(6, $h - 7);
            $this->drawLine($canvas, $w, $h, 8, $y1, $w - 9, $y2, $noiseColor);
        }

        for ($dot = 0; $dot < 75; $dot++) {
            $this->setPixel($canvas, $w, $h, random_int(0, $w - 1), random_int(0, $h - 1), $noiseColor);
        }

        $clean = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $code) ?: 'HAJI', 0, 8));
        $scale = 4;
        $charStep = 6 * $scale + 6;
        $startX = max(14, (int) (($w - strlen($clean) * $charStep) / 2));

        for ($i = 0; $i < strlen($clean); $i++) {
            $yOff = 24 + random_int(-6, 6);
            $this->drawChar($canvas, $w, $h, $clean[$i], $startX + $i * $charStep, $yOff, $scale, $fg);
        }

        return $this->encodePng($canvas, $w, $h);
    }

    /**
     * تولید تصویر PNG نمودار میله‌ای آمار (جایگزین chart.php).
     *
     * @param  array<string|int, int|float>  $values
     */
    public function renderBarChartPng(array $values, string $title = 'DAILY STATS'): string
    {
        $w = 500;
        $h = 280;
        $marginX = 34;
        $marginTop = 36;
        $marginBottom = 38;

        $canvas = $this->createCanvas($w, $h, [248, 250, 252]);
        $border = [203, 213, 225];
        $grid = [226, 232, 240];
        $axis = [100, 116, 139];
        $barPalette = [
            [79, 70, 229],
            [16, 185, 129],
            [14, 165, 233],
            [245, 158, 11],
        ];

        $this->drawText($canvas, $w, $h, strtoupper(substr($title, 0, 26)), $marginX, 12, 2, [30, 41, 59]);
        $this->drawRect($canvas, $w, $h, $marginX, $marginTop, $w - $marginX, $h - $marginBottom, $border);

        $plotH = $h - $marginTop - $marginBottom;
        $plotW = $w - 2 * $marginX;

        for ($i = 1; $i <= 4; $i++) {
            $gy = $marginTop + (int) ($plotH * ($i / 5));
            $this->drawLine($canvas, $w, $h, $marginX + 1, $gy, $w - $marginX - 1, $gy, $grid);
        }

        if ($values === []) {
            $this->drawText($canvas, $w, $h, 'NO DATA', (int) ($w / 2) - 42, (int) ($h / 2) - 6, 2, $axis);

            return $this->encodePng($canvas, $w, $h);
        }

        $maxVal = max(1, (int) max($values));
        $count = count($values);
        $slotW = max(12, (int) floor($plotW / max(1, $count)));
        $barW = max(8, min(38, (int) floor($slotW * 0.62)));

        $idx = 0;
        foreach ($values as $label => $rawVal) {
            $val = max(0, (int) $rawVal);
            $barH = (int) round(($val / $maxVal) * ($plotH - 18));
            $x1 = $marginX + ($idx * $slotW) + (int) (($slotW - $barW) / 2);
            $y2 = $h - $marginBottom - 1;
            $y1 = max($marginTop + 4, $y2 - $barH);
            $color = $barPalette[$idx % count($barPalette)];

            $this->fillRect($canvas, $w, $h, $x1, $y1, $x1 + $barW, $y2, $color);

            $valStr = (string) $val;
            $this->drawText($canvas, $w, $h, $valStr, $x1, max($marginTop + 2, $y1 - 12), 1, [30, 41, 59]);

            $lbl = strtoupper(substr((string) $label, -5));
            $this->drawText($canvas, $w, $h, $lbl, $x1, $h - $marginBottom + 8, 1, $axis);
            $idx++;
        }

        return $this->encodePng($canvas, $w, $h);
    }

    /**
     * @param  array{0: int, 1: int, 2: int}  $bg
     * @return array<int, string>
     */
    private function createCanvas(int $w, int $h, array $bg): array
    {
        $row = str_repeat(chr($bg[0]).chr($bg[1]).chr($bg[2]), $w);

        return array_fill(0, $h, $row);
    }

    /**
     * @param  array<int, string>  $canvas
     * @param  array{0: int, 1: int, 2: int}  $rgb
     */
    private function setPixel(array &$canvas, int $w, int $h, int $x, int $y, array $rgb): void
    {
        if ($x < 0 || $y < 0 || $x >= $w || $y >= $h) {
            return;
        }
        $off = $x * 3;
        $canvas[$y][$off] = chr($rgb[0]);
        $canvas[$y][$off + 1] = chr($rgb[1]);
        $canvas[$y][$off + 2] = chr($rgb[2]);
    }

    /**
     * @param  array<int, string>  $canvas
     * @param  array{0: int, 1: int, 2: int}  $rgb
     */
    private function fillRect(array &$canvas, int $w, int $h, int $x1, int $y1, int $x2, int $y2, array $rgb): void
    {
        $x1 = max(0, $x1);
        $y1 = max(0, $y1);
        $x2 = min($w - 1, $x2);
        $y2 = min($h - 1, $y2);

        for ($y = $y1; $y <= $y2; $y++) {
            for ($x = $x1; $x <= $x2; $x++) {
                $this->setPixel($canvas, $w, $h, $x, $y, $rgb);
            }
        }
    }

    /**
     * @param  array<int, string>  $canvas
     * @param  array{0: int, 1: int, 2: int}  $rgb
     */
    private function drawRect(array &$canvas, int $w, int $h, int $x1, int $y1, int $x2, int $y2, array $rgb): void
    {
        $this->drawLine($canvas, $w, $h, $x1, $y1, $x2, $y1, $rgb);
        $this->drawLine($canvas, $w, $h, $x1, $y2, $x2, $y2, $rgb);
        $this->drawLine($canvas, $w, $h, $x1, $y1, $x1, $y2, $rgb);
        $this->drawLine($canvas, $w, $h, $x2, $y1, $x2, $y2, $rgb);
    }

    /**
     * @param  array<int, string>  $canvas
     * @param  array{0: int, 1: int, 2: int}  $rgb
     */
    private function drawLine(array &$canvas, int $w, int $h, int $x0, int $y0, int $x1, int $y1, array $rgb): void
    {
        $dx = abs($x1 - $x0);
        $sx = $x0 < $x1 ? 1 : -1;
        $dy = -abs($y1 - $y0);
        $sy = $y0 < $y1 ? 1 : -1;
        $err = $dx + $dy;

        while (true) {
            $this->setPixel($canvas, $w, $h, $x0, $y0, $rgb);
            if ($x0 === $x1 && $y0 === $y1) {
                break;
            }
            $e2 = 2 * $err;
            if ($e2 >= $dy) {
                $err += $dy;
                $x0 += $sx;
            }
            if ($e2 <= $dx) {
                $err += $dx;
                $y0 += $sy;
            }
        }
    }

    /**
     * @param  array<int, string>  $canvas
     * @param  array{0: int, 1: int, 2: int}  $rgb
     */
    private function drawText(array &$canvas, int $w, int $h, string $text, int $x, int $y, int $scale, array $rgb): void
    {
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $this->drawChar($canvas, $w, $h, $text[$i], $x + $i * (6 * $scale), $y, $scale, $rgb);
        }
    }

    /**
     * @param  array<int, string>  $canvas
     * @param  array{0: int, 1: int, 2: int}  $rgb
     */
    private function drawChar(array &$canvas, int $w, int $h, string $ch, int $x, int $y, int $scale, array $rgb): void
    {
        $glyph = self::FONT_5X7[strtoupper($ch)] ?? self::FONT_5X7[' '];
        for ($gy = 0; $gy < 7; $gy++) {
            $row = $glyph[$gy];
            for ($gx = 0; $gx < 5; $gx++) {
                if ($row[$gx] === '1') {
                    $px = $x + $gx * $scale;
                    $py = $y + $gy * $scale;
                    $this->fillRect($canvas, $w, $h, $px, $py, $px + $scale - 1, $py + $scale - 1, $rgb);
                }
            }
        }
    }

    /**
     * @param  array<int, string>  $canvas
     */
    private function encodePng(array $canvas, int $w, int $h): string
    {
        $raw = '';
        for ($y = 0; $y < $h; $y++) {
            $raw .= "\x00".$canvas[$y];
        }

        $ihdr = pack('NNCCCCC', $w, $h, 8, 2, 0, 0, 0);
        $idat = gzcompress($raw, 6) ?: $raw;

        return "\x89PNG\r\n\x1a\n"
            .$this->pngChunk('IHDR', $ihdr)
            .$this->pngChunk('IDAT', $idat)
            .$this->pngChunk('IEND', '');
    }

    private function pngChunk(string $type, string $data): string
    {
        $len = pack('N', strlen($data));
        $crc = pack('N', crc32($type.$data));

        return $len.$type.$data.$crc;
    }
}
