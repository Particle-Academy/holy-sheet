<?php

declare(strict_types=1);

namespace HolySheet\Writer\Format;

use HolySheet\Reader\Format\NumFmtParser;
use HolySheet\Workbook\CellFormat;

/**
 * Builds the Excel number format string for a CellFormat.
 *
 * Returns null if the format requires no numFmt (e.g. plain text). The
 * returned string is what goes into <numFmt formatCode="...">. Built-in
 * Excel formats use ids < 164 — we always emit custom format codes
 * (>= 164) for predictability across Excel versions.
 */
final class NumFmtBuilder
{
    /** The layout a date has when nothing says otherwise. */
    public const DATE_CODES = ['date' => 'yyyy-mm-dd', 'datetime' => 'yyyy-mm-dd hh:mm:ss'];

    public static function build(CellFormat $format): ?string
    {
        $df = $format->displayFormat;
        $decimals = $format->decimals;

        // Excel's own code for text: what is typed into the cell stays as typed.
        if ($df === 'text') {
            return '@';
        }
        if ($df === null || $df === 'auto') {
            // Decimal places alone round what is shown. A `formatCode` has its own.
            $alone = $decimals !== null && ($df === 'auto' || $format->formatCode === null || $format->formatCode === '');

            return $alone ? ($decimals > 0 ? '0.'.str_repeat('0', $decimals) : '0') : null;
        }

        return match ($df) {
            'number' => self::numberFormat($decimals),
            'percentage' => self::percentFormat($decimals),
            'currency' => self::currencyFormat($format->currency, $decimals),
            'date', 'datetime' => self::dateFormat($df, $format->formatCode),
            default => null,
        };
    }

    /**
     * A date's own layout (`dd/mm/yyyy`) beside its displayFormat is the one to
     * write, as long as it is a layout for that: a code left over from another
     * displayFormat is not.
     */
    private static function dateFormat(string $df, ?string $code): string
    {
        return $code !== null && (NumFmtParser::parse($code)['displayFormat'] ?? null) === $df ? $code : self::DATE_CODES[$df];
    }

    private static function numberFormat(?int $decimals): string
    {
        if ($decimals === null || $decimals <= 0) {
            return '#,##0';
        }
        return '#,##0.' . str_repeat('0', $decimals);
    }

    private static function percentFormat(?int $decimals): string
    {
        $d = $decimals ?? 1;
        if ($d <= 0) return '0%';
        return '0.' . str_repeat('0', $d) . '%';
    }

    private static function currencyFormat(?string $currency, ?int $decimals): string
    {
        // Yuan and yen share a sign. The locale beside it is what lets a reader
        // tell them apart; both show as "¥".
        $symbol = strtoupper($currency ?? 'USD') === 'CNY' ? '[$¥-804]' : '"'.self::currencySymbol($currency ?? 'USD').'"';
        $d = $decimals ?? 2;
        $body = $d <= 0 ? '#,##0' : ('#,##0.' . str_repeat('0', $d));
        // Format like:  "$"#,##0.00;-"$"#,##0.00
        return "{$symbol}{$body};-{$symbol}{$body}";
    }

    private static function currencySymbol(string $iso): string
    {
        return match (strtoupper($iso)) {
            'USD' => '$',
            'EUR' => '€',
            'GBP' => '£',
            'JPY' => '¥',
            'INR' => '₹',
            'AUD' => 'A$',
            'CAD' => 'C$',
            'CHF' => 'CHF',
            'KRW' => '₩',
            default => $iso . ' ',
        };
    }
}
