<?php

declare(strict_types=1);

namespace HolySheet\Reader\Format;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Excel serial number → ISO-8601 string (companion to Writer\Format\DateConverter).
 *
 * Anchors to 1899-12-30 (matches Excel's 1900 leap-year quirk for
 * dates after 1900-03-01). Fractional days encode time-of-day —
 * `$includeTime` controls whether the result includes the time portion.
 *
 * A workbook that declares `<workbookPr date1904="1"/>` counts from 1904-01-01
 * instead (the old Mac default), so the same serial is a date 1462 days later.
 * `$date1904` selects that epoch; reading it with the 1900 one put every date in
 * such a file four years early.
 */
final class DateInverter
{
    /** 1000-01-01T00:00:00Z and 9999-12-31T23:59:59Z, the dates ISO text can hold in four digits. */
    private const FIRST = -30610224000;
    private const LAST = 253402300799;

    /**
     * What `read()` returns for a date cell's serial: `YYYY-MM-DD`, with the time
     * of day when `$includeTime` asks for it or the value has one. The format of
     * the cell says how it is SHOWN; a time it does not show is still part of the
     * value. Null when no four-digit year holds it: that number is not a date.
     */
    public static function valueOf(float|int $serial, bool $includeTime = false, bool $date1904 = false): ?string
    {
        $seconds = round(((float) $serial) * 86400);
        $unix = $seconds + ($date1904 ? -2082844800 : -2209161600);
        if (!($unix >= self::FIRST && $unix <= self::LAST)) return null;

        return self::toIso($serial, $includeTime || fmod($seconds, 86400) != 0.0, $date1904);
    }

    public static function toIso(float|int $serial, bool $includeTime = false, bool $date1904 = false): string
    {
        $epoch = new DateTimeImmutable($date1904 ? '1904-01-01 00:00:00' : '1899-12-30 00:00:00', new DateTimeZone('UTC'));
        $secondsSinceEpoch = (int) round(((float) $serial) * 86400);
        $dt = $epoch->modify("+{$secondsSinceEpoch} seconds");
        return $includeTime
            ? $dt->format('Y-m-d\TH:i:s\Z')
            : $dt->format('Y-m-d');
    }
}
