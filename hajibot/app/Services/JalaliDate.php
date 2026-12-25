<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

class JalaliDate
{
    public const MONTH_NAMES = [
        1 => 'فروردین',
        2 => 'اردیبهشت',
        3 => 'خرداد',
        4 => 'تیر',
        5 => 'مرداد',
        6 => 'شهریور',
        7 => 'مهر',
        8 => 'آبان',
        9 => 'آذر',
        10 => 'دی',
        11 => 'بهمن',
        12 => 'اسفند',
    ];

    /**
     * تبدیل تاریخ میلادی به شمسی [year, month, day].
     * محاسبه الگوریتمی بدون تغییر timezone سراسری PHP.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    public function gregorianToJalali(int $gy, int $gm, int $gd): array
    {
        $gdm = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334];
        $gy2 = ($gm > 2) ? ($gy + 1) : $gy;
        $days = 355666 + (365 * $gy)
            + intdiv($gy2 + 3, 4)
            - intdiv($gy2 + 99, 100)
            + intdiv($gy2 + 399, 400)
            + $gd + $gdm[$gm - 1];

        $jy = -1595 + (33 * intdiv($days, 12053));
        $days %= 12053;
        $jy += 4 * intdiv($days, 1461);
        $days %= 1461;

        if ($days > 365) {
            $jy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }

        if ($days < 186) {
            $jm = 1 + intdiv($days, 31);
            $jd = 1 + ($days % 31);
        } else {
            $jm = 7 + intdiv($days - 186, 30);
            $jd = 1 + (($days - 186) % 30);
        }

        return [$jy, $jm, $jd];
    }

    /**
     * تبدیل تاریخ شمسی به میلادی 'YYYY-MM-DD'.
     */
    public function jalaliToGregorianString(string $jalaliDate): ?string
    {
        if (! preg_match('/^(\d{4})[\/\-](\d{1,2})[\/\-](\d{1,2})$/', trim($jalaliDate), $m)) {
            return null;
        }
        $jy = (int) $m[1];
        $jm = (int) $m[2];
        $jd = (int) $m[3];
        if ($jm < 1 || $jm > 12 || $jd < 1 || $jd > 31) {
            return null;
        }
        if ($jm >= 7 && $jd > 30) {
            return null;
        }

        $origJy = $jy;
        $jy += 1595;
        $days = -355668 + (365 * $jy)
            + (intdiv($jy, 33) * 8)
            + intdiv(($jy % 33) + 3, 4)
            + $jd
            + ($jm < 7 ? ($jm - 1) * 31 : (($jm - 7) * 30) + 186);

        $gy = 400 * intdiv($days, 146097);
        $days %= 146097;
        if ($days > 36524) {
            $gy += 100 * intdiv(--$days, 36524);
            $days %= 36524;
            if ($days >= 365) {
                $days++;
            }
        }
        $gy += 4 * intdiv($days, 1461);
        $days %= 1461;
        if ($days > 365) {
            $gy += intdiv($days - 1, 365);
            $days = ($days - 1) % 365;
        }
        $gd = $days + 1;
        $salA = [0, 31, (($gy % 4 === 0 && $gy % 100 !== 0) || ($gy % 400 === 0)) ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
        for ($gm = 0; $gm < 13 && $gd > $salA[$gm]; $gm++) {
            $gd -= $salA[$gm];
        }

        // Exact round-trip check validates Esfand 30 leap years and every month length
        if ($this->gregorianToJalali($gy, $gm, $gd) !== [$origJy, $jm, $jd]) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $gy, $gm, $gd);
    }

    public function now(): Carbon
    {
        return Carbon::now('Asia/Tehran');
    }

    public function today(): string
    {
        return $this->formatDate($this->now());
    }

    public function nowTime(): string
    {
        return $this->now()->format('H:i:s');
    }

    public function formatDate(CarbonInterface|int|null $date = null): string
    {
        $c = $this->normalizeCarbon($date);
        [$jy, $jm, $jd] = $this->gregorianToJalali((int) $c->format('Y'), (int) $c->format('n'), (int) $c->format('j'));

        return sprintf('%04d/%02d/%02d', $jy, $jm, $jd);
    }

    public function formatClock(CarbonInterface|int|null $date = null): string
    {
        return $this->normalizeCarbon($date)->format('H:i');
    }

    public function formatDateTime(CarbonInterface|int|null $date = null): string
    {
        $c = $this->normalizeCarbon($date);

        return $this->formatDate($c).' '.$c->format('H:i');
    }

    public function normalizeDigits(string $input): string
    {
        return strtr($input, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
    }

    private function normalizeCarbon(CarbonInterface|int|null $date): CarbonInterface
    {
        if ($date instanceof CarbonInterface) {
            return $date->copy()->setTimezone('Asia/Tehran');
        }
        if (is_int($date)) {
            return Carbon::createFromTimestamp($date, 'Asia/Tehran');
        }

        return $this->now();
    }
}
