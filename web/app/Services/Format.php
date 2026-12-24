<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

final class Format
{
    public static function number(int|float $n, int $decimals = 0): string
    {
        return (string) Number::format($n, $decimals, locale: app()->getLocale());
    }

    /** Decimal units, as mail providers count them. */
    public static function bytes(int|float $n): string
    {
        $units = explode(' ', (string) __('ui.units'));
        $i = 0;
        while ($n >= 1000 && $i < count($units) - 1) {
            $n /= 1000;
            $i++;
        }

        return self::number($n, $i > 1 && $n < 100 ? 1 : 0)."\u{a0}".$units[$i];
    }

    public static function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 60 => (string) __('ui.less_than_minute'),
            $seconds < 3600 => intdiv($seconds, 60)."\u{a0}min",
            $seconds < 172800 => intdiv($seconds, 3600)."\u{a0}h\u{a0}".str_pad((string) (intdiv($seconds, 60) % 60), 2, '0', STR_PAD_LEFT),
            default => trans_choice('ui.days', (int) round($seconds / 86400)),
        };
    }

    public static function when(?Carbon $at): string
    {
        return $at === null ? '–' : $at->copy()->timezone(config('app.timezone'))->isoFormat('lll');
    }
}
