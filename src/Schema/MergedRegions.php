<?php

declare(strict_types=1);

namespace HolySheet\Schema;

use HolySheet\Workbook\CellAddress;

/** The same merge-address contract at validation and at reader export. */
final class MergedRegions
{
    private const HINT = 'A merged region is an object: {"start":"A1","end":"D1"}. Use A1 cell addresses on this sheet.';

    public static function isAddress(mixed $value): bool
    {
        // Check the literal A1 spelling before the runtimes trim or uppercase it.
        if (! is_string($value) || strlen($value) > 40 || preg_match('/^[A-Za-z]+[0-9]+$/D', $value) !== 1) {
            return false;
        }
        $cell = CellAddress::parse($value);

        return $cell !== null && $cell[0] <= 16383 && $cell[1] >= 1 && $cell[1] <= 1048576;
    }

    /** @return list<array{0:string,1:string,2:string,3:mixed,4:string}> */
    public static function problems(mixed $list): array
    {
        if (! is_array($list) || ($list !== [] && ! array_is_list($list))) {
            return [['', 'a list of merged regions', self::typeOf($list), $list,
                'mergedRegions is a list: [{"start":"A1","end":"D1"}].']];
        }

        $out = [];
        foreach ($list as $k => $merge) {
            if (! is_array($merge) || ($merge !== [] && array_is_list($merge))) {
                $out[] = ["[{$k}]", 'object {start, end}', self::typeOf($merge), $merge, self::HINT];
                continue;
            }
            foreach (['start', 'end'] as $key) {
                $address = $merge[$key] ?? null;
                if (! self::isAddress($address)) {
                    $out[] = ["[{$k}].{$key}", 'an A1 cell address', self::typeOf($address), $address, self::HINT];
                }
            }
        }

        return $out;
    }

    private static function typeOf(mixed $value): string
    {
        return is_array($value) ? (array_is_list($value) ? 'array' : 'object') : get_debug_type($value);
    }
}
