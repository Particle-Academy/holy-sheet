<?php

declare(strict_types=1);

namespace HolySheet\Tests\Support {
    final class BoundedXml
    {
        public static bool $watch = false;

        public static int $largest = 0;
    }
}

namespace HolySheet\Archive {
    function simplexml_load_string(...$arguments)
    {
        if (\HolySheet\Tests\Support\BoundedXml::$watch) {
            \HolySheet\Tests\Support\BoundedXml::$largest = max(\HolySheet\Tests\Support\BoundedXml::$largest, strlen($arguments[0]));
        }

        return \simplexml_load_string(...$arguments);
    }
}
