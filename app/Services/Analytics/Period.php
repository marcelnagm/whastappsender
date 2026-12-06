<?php

namespace App\Services\Analytics;

use Carbon\Carbon;

/** The look-back window shared by the analytics reports: days clamped to 7..365 (default 90). */
class Period
{
    public static function days(?int $days, int $default = 90): int
    {
        return min(max($days ?: $default, 7), 365);
    }

    public static function since(?int $days, int $default = 90): Carbon
    {
        return now()->subDays(self::days($days, $default))->startOfDay();
    }
}
