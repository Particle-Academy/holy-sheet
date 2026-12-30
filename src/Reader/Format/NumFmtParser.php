<?php

declare(strict_types=1);

namespace HolySheet\Reader\Format;

/**
 * Reverse of Writer\Format\NumFmtBuilder.
 *
 * Maps an Excel number format code (or built-in numFmtId) back to a
 * Holy Sheet `displayFormat + decimals + currency` triple. Designed to
 * recognize:
 *   - All format codes Holy Sheet's writer emits (the common path)
 *   - The 50 standard built-in numFmtIds (so foreign Excel files still describe cleanly)
 *
 * Returns null when a number would be shown differently by the triple than by
 * the code: `0` has no thousands separator, `#,##0;(#,##0)` puts negatives in
 * brackets. The caller keeps the raw code in `CellFormat::$formatCode`.
 *
 * A currency is only ever returned WITH its name. A currency without one is
 * what everything downstream shows as US dollars, so a sign this class cannot
 * name (`"kr"`) is not a currency here: it is a code to keep as it is.
 *
 * Codes come from untrusted files. Everything here is one pass over the code;
 * don't bring back a pattern like `/\[[^\]]*\]/`, which rescans the rest of the
 * code from every unclosed bracket.
 */
final class NumFmtParser
{
    /** Built-in Excel numFmtIds (0–49). */
    private const BUILTIN = [
        0 => 'General',
        1 => '0',
        2 => '0.00',
        3 => '#,##0',
        4 => '#,##0.00',
        // 5 to 8, 42 and 44 show the currency of whoever opens the file, which
        // the file does not name. These are the same formats without the sign.
        5 => '#,##0 ;(#,##0)',
        6 => '#,##0 ;[Red](#,##0)',
        7 => '#,##0.00;(#,##0.00)',
        8 => '#,##0.00;[Red](#,##0.00)',
        9 => '0%',
        10 => '0.00%',
        11 => '0.00E+00',
        12 => '# ?/?',
        13 => '# ??/??',
        14 => 'mm-dd-yy',
        15 => 'd-mmm-yy',
        16 => 'd-mmm',
        17 => 'mmm-yy',
        18 => 'h:mm AM/PM',
        19 => 'h:mm:ss AM/PM',
        20 => 'h:mm',
        21 => 'h:mm:ss',
        22 => 'm/d/yy h:mm',
        37 => '#,##0 ;(#,##0)',
        38 => '#,##0 ;[Red](#,##0)',
        39 => '#,##0.00;(#,##0.00)',
        40 => '#,##0.00;[Red](#,##0.00)',
        41 => '_(* #,##0_);_(* \(#,##0\);_(* "-"_);_(@_)',
        42 => '_(* #,##0_);_(* \(#,##0\);_(* "-"_);_(@_)',
        43 => '_(* #,##0.00_);_(* \(#,##0.00\);_(* "-"??_);_(@_)',
        44 => '_(* #,##0.00_);_(* \(#,##0.00\);_(* "-"??_);_(@_)',
        45 => 'mm:ss',
        46 => '[h]:mm:ss',
        47 => 'mmss.0',
        48 => '##0.0E+0',
        49 => '@',
    ];

    /** Currency symbol → ISO code lookup, mirroring NumFmtBuilder::currencySymbol(). */
    public const SYMBOL_TO_ISO = [
        '$' => 'USD',
        '€' => 'EUR',
        '£' => 'GBP',
        '¥' => 'JPY', // also CNY in writer, but JPY is the more common single-byte read
        '₹' => 'INR',
        '₩' => 'KRW',
        'A$' => 'AUD',
        'C$' => 'CAD',
        'CHF' => 'CHF',
    ];

    /** ISO 4217 codes in use: what tells `"NZD "#,##0` from `"QTY "#,##0`. */
    private const ISO_4217 = 'AED AFN ALL AMD ANG AOA ARS AUD AWG AZN BAM BBD BDT BGN BHD BIF BMD BND BOB BRL BSD BTN'
        .' BWP BYN BZD CAD CDF CHF CLP CNY COP CRC CUP CVE CZK DJF DKK DOP DZD EGP ERN ETB EUR FJD'
        .' FKP GBP GEL GHS GIP GMD GNF GTQ GYD HKD HNL HTG HUF IDR ILS INR IQD IRR ISK JMD JOD JPY'
        .' KES KGS KHR KMF KPW KRW KWD KYD KZT LAK LBP LKR LRD LSL LYD MAD MDL MGA MKD MMK MNT MOP'
        .' MRU MUR MVR MWK MXN MYR MZN NAD NGN NIO NOK NPR NZD OMR PAB PEN PGK PHP PKR PLN PYG QAR'
        .' RON RSD RUB RWF SAR SBD SCR SDG SEK SGD SHP SLE SOS SRD SSP STN SVC SYP SZL THB TJS TMT'
        .' TND TOP TRY TTD TWD TZS UAH UGX USD UYU UZS VED VES VND VUV WST XAF XCD XCG XOF XPF YER'
        .' ZAR ZMW ZWG';

    /**
     * Signs several countries share, by the locale (Windows LCID, hex) that
     * settles which one is meant: `[$$-1409]` is New Zealand's. A locale not
     * listed names no currency.
     */
    private const LOCALE_SIGNS = [
        '409' => ['USD', ['$', 'US$']],
        '1409' => ['NZD', ['$', 'NZ$']],
        'C09' => ['AUD', ['$', 'A$', 'AU$']],
        '1009' => ['CAD', ['$', 'C$', 'CA$']],
        'C0C' => ['CAD', ['$', 'C$', 'CA$']],
        '1004' => ['SGD', ['$', 'S$']],
        'C04' => ['HKD', ['$', 'HK$']],
        '404' => ['TWD', ['$', 'NT$']],
        '80A' => ['MXN', ['$', 'MX$']],
        '809' => ['GBP', ['£']],
        '411' => ['JPY', ['¥', '￥']],
        '804' => ['CNY', ['¥', '￥']],
        '41D' => ['SEK', ['kr']],
        '406' => ['DKK', ['kr', 'kr.']],
        '414' => ['NOK', ['kr']],
        '40F' => ['ISK', ['kr', 'kr.']],
    ];

    /** Signs whose currency depends on the country when one is given. */
    public const SHARED_SIGNS = ['$', '£', '¥'];

    /**
     * @return array{displayFormat:string,decimals?:int,currency?:string}|null
     */
    public static function parse(?string $formatCode): ?array
    {
        $parsed = self::describe($formatCode);

        // `decimals` goes to 10. A code with more is kept as it is.
        return ($parsed['decimals'] ?? 0) > 10 ? null : $parsed;
    }

    /** The code of a built-in number format, or null for an id that has none. */
    public static function builtin(int $id): ?string
    {
        return self::BUILTIN[$id] ?? null;
    }

    /** @return array{displayFormat:string,decimals?:int,currency?:string}|null */
    private static function describe(?string $formatCode): ?array
    {
        if ($formatCode === null) return null;
        $code = $formatCode;

        // General / text / number-without-format
        if ($code === '' || $code === 'General' || $code === '@') {
            return ['displayFormat' => $code === '@' ? 'text' : 'auto'];
        }

        // Date / datetime
        if (self::looksLikeDate($code)) {
            return ['displayFormat' => self::hasTimeComponent($code) ? 'datetime' : 'date'];
        }

        // A number or a percentage exactly as NumFmtBuilder writes it. A negative
        // section that only repeats it behind a minus shows the same.
        if (preg_match('/^(#,##0(?:\.0+)?|0(?:\.0+)?%)(?:;-\1)?$/D', $code, $m) === 1) {
            return ['displayFormat' => str_ends_with($m[1], '%') ? 'percentage' : 'number', 'decimals' => self::decimalsAfter($code, '0')];
        }

        // Currency: a quoted sign the writer has, or a currency written by its letters
        $currency = self::writtenCurrency($code);
        if ($currency !== null) {
            return ['displayFormat' => 'currency', 'decimals' => self::decimalsAfter($code, '0'), 'currency' => $currency];
        }

        return null;
    }

    /**
     * @return array{displayFormat:string,decimals?:int,currency?:string}|null
     */
    public static function parseBuiltin(int $id): ?array
    {
        $code = self::BUILTIN[$id] ?? null;
        if ($code === null) return null;
        return self::parse($code);
    }

    /**
     * The currency a code names, when it is certain; null otherwise. For a code
     * parse() does not describe (`[$NZ$-1409]#,##0.00`, `#,##0.00 "€"`), so the
     * reader can say which currency it is beside the code it keeps. `"kr"` alone
     * is four countries' sign and names none.
     */
    public static function currencyOf(string $code): ?string
    {
        $found = null;
        foreach (self::scan($code)['signs'] as [$sign, $locale]) {
            $iso = self::isoOf($sign, $locale);
            if ($iso === null || $iso === $found) continue;
            if ($found !== null) return null; // two currencies: it names neither
            $found = $iso;
        }
        return $found;
    }

    /**
     * The ISO code of one currency sign, or null when it does not settle one.
     *
     * @param  ?string  $locale  the LCID beside it (`1409` in `[$$-1409]`), when there is one
     */
    public static function isoOf(string $sign, ?string $locale = null): ?string
    {
        $sign = trim(str_replace(["\u{00A0}", "\u{202F}"], ' ', $sign));
        if (self::isIso($sign)) return $sign;

        $shared = in_array($sign, self::SHARED_SIGNS, true);
        if (isset(self::SYMBOL_TO_ISO[$sign]) && !($shared && $locale !== null)) {
            return self::SYMBOL_TO_ISO[$sign];
        }
        if ($locale === null) return null;

        [$iso, $signs] = self::LOCALE_SIGNS[strtoupper(ltrim($locale, '0'))] ?? [null, []];

        return in_array($sign, $signs, true) ? $iso : null;
    }

    private static function isIso(string $code): bool
    {
        return strlen($code) === 3 && preg_match('/^[A-Z]{3}$/D', $code) === 1 && str_contains(' '.self::ISO_4217.' ', ' '.$code.' ');
    }

    /** The currency of a code in the shape NumFmtBuilder writes, or null. */
    private static function writtenCurrency(string $code): ?string
    {
        if ($code[0] === '"') {
            $end = strpos($code, '"', 1);
            if ($end === false) return null;
            $text = substr($code, 1, $end - 1);
            if (!isset(self::SYMBOL_TO_ISO[$text]) && preg_match('/^[A-Z]{3} $/D', $text) !== 1) return null;
            $iso = self::SYMBOL_TO_ISO[$text] ?? substr($text, 0, 3);
            // `"CHF "#,##0`: the writer has a sign for this one, so it would show
            // as something else (`CHF5`, `$5` for `"USD "`). The code is kept.
            if (!isset(self::SYMBOL_TO_ISO[$text]) && ($iso === 'CNY' || in_array($iso, self::SYMBOL_TO_ISO, true))) return null;
            $token = substr($code, 0, $end + 1);
        } elseif (str_starts_with($code, '[$¥-804]')) {
            $iso = 'CNY';
            $token = '[$¥-804]';
        } else {
            return null;
        }

        // Three letters are a currency when they are a known one, or when the
        // code is exactly the two sections the writer emits for any code.
        $rest = substr($code, strlen($token));
        if (!str_starts_with($rest, '#,##0')) return null;
        $length = 5;
        if (($rest[5] ?? '') === '.') {
            $zeros = strspn($rest, '0', 6);
            if ($zeros === 0) return null;
            $length = 6 + $zeros;
        }
        $negative = substr($rest, $length);
        if ($negative === '') return self::isIso($iso) ? $iso : null;

        return $negative === ';-'.$token.substr($rest, 0, $length) ? $iso : null;
    }

    /**
     * One pass over a code: `bare` is the code without its literal text, padding
     * and brackets; `signs` is every candidate for a currency sign in the first
     * section, with the locale written beside it.
     *
     * @return array{bare:string,signs:list<array{0:string,1:?string}>}
     */
    private static function scan(string $code): array
    {
        $bare = '';
        $signs = [];
        $first = true;
        $length = strlen($code);
        for ($i = 0; $i < $length; $i++) {
            // Everything up to the next character that means something here
            // (0xC2 and 0xE2 lead the non-ASCII signs).
            $run = strcspn($code, "\"[\\_*;$\xC2\xE2", $i);
            if ($run > 0) {
                $bare .= substr($code, $i, $run);
                $i += $run;
                if ($i >= $length) break;
            }
            $ch = $code[$i];
            if ($ch === '"' || $ch === '[') {
                $end = strpos($code, $ch === '"' ? '"' : ']', $i + 1);
                if ($end === false) break;
                $text = substr($code, $i + 1, $end - $i - 1);
                if ($ch === '[' && preg_match('/^(h+|m+|s+)$/iD', $text) === 1) {
                    $bare .= $text; // elapsed time, `[h]:mm`
                } elseif ($first && $ch === '"') {
                    $signs[] = [$text, null];
                } elseif ($first && str_starts_with($text, '$')) {
                    $dash = strpos($text, '-');
                    // Excel always writes the locale. Without one a shared
                    // sign (`[$$]`) has not said whose it is.
                    $signs[] = $dash === false
                        ? [substr($text, 1), '']
                        : [substr($text, 1, $dash - 1), substr($text, $dash + 1)];
                }
                $i = $end;
            } elseif ($ch === '_' || $ch === '*') {
                $i++;
            } elseif ($ch === ';') {
                $first = false;
                $bare .= $ch;
            } else {
                $escaped = $ch === '\\';
                $sign = self::signAt($code, $escaped ? $i + 1 : $i);
                if ($sign !== null) {
                    if ($first) $signs[] = [$sign, null];
                    $i += strlen($sign) - ($escaped ? 0 : 1);
                } elseif ($escaped) {
                    $i++;
                } else {
                    $bare .= $ch;
                }
            }
        }

        return ['bare' => $bare, 'signs' => $signs];
    }

    /** The one-character currency sign at a byte offset, or null. */
    private static function signAt(string $code, int $at): ?string
    {
        foreach (['$', '€', '£', '¥', '₹', '₩'] as $sign) {
            if (substr_compare($code, $sign, min($at, strlen($code)), strlen($sign)) === 0) return $sign;
        }

        return null;
    }

    private static function looksLikeDate(string $code): bool
    {
        return preg_match('/[ymd]/i', self::scan($code)['bare']) === 1;
    }

    private static function hasTimeComponent(string $code): bool
    {
        $stripped = self::scan($code)['bare'];
        return preg_match('/[hHsS]/', $stripped) === 1
            || stripos($stripped, 'mm:') !== false; // m: typically minutes (not month) in time formats
    }

    private static function decimalsAfter(string $code, string $needle): int
    {
        // First positive section before any ;
        $section = explode(';', $code)[0];
        if (preg_match('/0\.(0+)/', $section, $m) === 1) {
            return strlen($m[1]);
        }
        return 0;
    }
}
