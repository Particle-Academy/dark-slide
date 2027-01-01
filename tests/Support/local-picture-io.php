<?php

declare(strict_types=1);

/*
 * Stand-ins for the file functions the picture code calls, so a test can count
 * the calls and answer for a network share without reaching for one. Loaded by
 * tests/Pest.php: PHP remembers which function an unqualified call reached the
 * first time, so they must exist before any package code runs.
 */

namespace DarkSlide\Writer {
    function is_file(string $path): bool
    {
        \LocalPictureIo::hit($path);

        return \LocalPictureIo::fake($path) ? \LocalPictureIo::key($path) === '//example.com/pictures/red.png' : \is_file($path);
    }
    function file_get_contents(string $path, mixed ...$args): string|false
    {
        \LocalPictureIo::hit($path);

        return \LocalPictureIo::fake($path) ? (\LocalPictureIo::key($path) === '//example.com/pictures/red.png' ? \LocalPictureIo::$networkBytes : false) : \file_get_contents($path, ...$args);
    }
}

namespace DarkSlide\Images {
    function is_file(string $path): bool
    {
        \LocalPictureIo::hit($path);

        return \LocalPictureIo::fake($path) ? \LocalPictureIo::key($path) === '//example.com/pictures/red.png' : \is_file($path);
    }
    function is_dir(string $path): bool
    {
        return \LocalPictureIo::fake($path) ? \LocalPictureIo::key($path) === '//example.com/pictures' : \is_dir($path);
    }
    function realpath(string $path): string|false
    {
        \LocalPictureIo::hit($path);

        return $path === \LocalPictureIo::$networkAlias ? '//example.com/pictures/red.png' : (\LocalPictureIo::fake($path) ? \LocalPictureIo::key($path) : \realpath($path));
    }
    function file_get_contents(string $path, mixed ...$args): string|false
    {
        \LocalPictureIo::hit($path);

        return \LocalPictureIo::fake($path) ? (\LocalPictureIo::key($path) === '//example.com/pictures/red.png' ? \LocalPictureIo::$networkBytes : false) : \file_get_contents($path, ...$args);
    }
}

namespace {
    final class LocalPictureIo
    {
        public static bool $enabled = false;

        public static int $calls = 0;

        public static array $watched = [];

        public static bool $fakeNetwork = false;

        public static string $networkBytes = '';

        public static string $networkAlias = '';

        public static function key(string $path): string
        {
            return str_replace('\\', '/', $path);
        }

        public static function fake(string $path): bool
        {
            return self::$fakeNetwork && str_starts_with(self::key($path), '//example.com/');
        }

        public static function hit(string $path): void
        {
            if (self::$enabled && in_array($path, self::$watched, true)) {
                self::$calls++;
            }
        }
    }
}
