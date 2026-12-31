<?php

declare(strict_types=1);

// Loaded before package code: count calls while still running the real parser.
namespace DarkSlide\Archive {
    function simplexml_load_string(string $xml, mixed ...$args): \SimpleXMLElement|false
    {
        \DarkSlide\Tests\Support\PartParseCount::hit($xml);

        return \simplexml_load_string($xml, ...$args);
    }
}

namespace DarkSlide\Tests\Support {
    final class PartParseCount
    {
        public static array $watched = [];

        public static array $counts = [];

        public static function watch(array $parts): void
        {
            self::$watched = [];
            self::$counts = [];
            foreach ($parts as $name => $xml) {
                self::$watched[hash('sha256', $xml)] = $name;
                self::$counts[$name] = 0;
            }
        }

        public static function hit(string $xml): void
        {
            if (self::$watched !== []) {
                $name = self::$watched[hash('sha256', $xml)] ?? null;
                if ($name !== null) {
                    self::$counts[$name]++;
                }
            }
        }

        public static function stop(): void
        {
            self::$watched = [];
        }
    }
}
