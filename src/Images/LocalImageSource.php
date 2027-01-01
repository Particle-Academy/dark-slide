<?php

declare(strict_types=1);

namespace DarkSlide\Images;

use DarkSlide\Archive\PartXml;
use InvalidArgumentException;

/** @internal Host permission for local picture addresses; never document data. */
final class LocalImageSource
{
    public static function validate(bool|string|array $permission): void
    {
        if (is_bool($permission)) {
            return;
        }
        $folders = is_string($permission) ? [$permission] : $permission;
        if (! array_is_list($folders)) {
            throw new InvalidArgumentException('allowLocalImages must be false, true, a folder or a list of folders.');
        }
        foreach ($folders as $folder) {
            if (! is_string($folder) || $folder === '' || str_contains($folder, "\0") || str_contains($folder, '://')) {
                throw new InvalidArgumentException('allowLocalImages requires non-empty local folder names.');
            }
        }
    }

    /** @return array{bytes: string, mime: string}|null */
    public static function read(string $src, bool|string|array $permission): ?array
    {
        $path = self::path($src, $permission);
        if ($path === null) {
            return null;
        }
        $bytes = @file_get_contents($path);
        if ($bytes === false) {
            return null;
        }
        $mime = self::mime($bytes);

        return $mime === null ? null : ['bytes' => $bytes, 'mime' => $mime];
    }

    /** Resolve to an authorized regular file before opening it. */
    public static function path(string $src, bool|string|array $permission): ?string
    {
        self::validate($permission);
        if ($permission === false || $permission === [] || $src === '' || str_contains($src, "\0")) {
            return null;
        }
        $path = $src;
        if (str_starts_with($path, 'file://')) {
            $path = substr($path, 7);
            if (PHP_OS_FAMILY === 'Windows' && preg_match('~^/[A-Za-z]:[/\\\\]~', $path)) {
                $path = substr($path, 1);
            }
            if ($path !== '' && ! in_array($path[0], ['/', '\\'], true) && preg_match('~^[A-Za-z]:[/\\\\]~', $path) !== 1) {
                $path = '//'.$path;
            }
        } elseif (str_contains($path, '://')) {
            return null;
        }

        $folders = $permission === true ? [] : (is_string($permission) ? [$permission] : $permission);
        $absolute = $path !== '' && ($path[0] === '/' || (PHP_OS_FAMILY === 'Windows' && ($path[0] === '\\' || preg_match('~^[A-Za-z]:[/\\\\]~', $path) === 1)));
        if (! $absolute && $folders !== []) {
            $path = rtrim($folders[0], PHP_OS_FAMILY === 'Windows' ? '/\\' : '/').DIRECTORY_SEPARATOR.$path;
        }
        $networkFolders = array_filter($folders, self::network(...));
        if (self::network($path) && $networkFolders === []) {
            return null;
        }
        $real = realpath($path);
        if ($real === false) {
            return null;
        }
        if (self::network($real) && $networkFolders === []) {
            return null;
        }
        if (! is_file($real)) {
            return null;
        }
        if ($permission === true) {
            return $real;
        }
        foreach ($folders as $folder) {
            if ((self::network($path) || self::network($real)) && ! self::network($folder)) {
                continue;
            }
            $base = realpath($folder);
            if ($base !== false && is_dir($base) && self::inside($real, $base)) {
                return $real;
            }
        }

        return null;
    }

    private static function network(string $path): bool
    {
        return strlen($path) >= 2 && str_contains('/\\', $path[0]) && str_contains('/\\', $path[1]);
    }

    private static function inside(string $path, string $folder, bool $windows = PHP_OS_FAMILY === 'Windows'): bool
    {
        if ($windows) {
            $path = str_replace('\\', '/', $path);
            $folder = str_replace('\\', '/', $folder);
        }
        $folder = rtrim($folder, '/').'/';

        return $windows
            ? strncasecmp($path, $folder, strlen($folder)) === 0
            : str_starts_with($path, $folder);
    }

    private static function mime(string $bytes): ?string
    {
        $mime = match (true) {
            str_starts_with($bytes, "\x89PNG\r\n\x1a\n") && substr($bytes, 12, 4) === 'IHDR' => 'image/png',
            str_starts_with($bytes, 'GIF87a'), str_starts_with($bytes, 'GIF89a') => 'image/gif',
            str_starts_with($bytes, "\xFF\xD8") => 'image/jpeg',
            str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
        if ($mime !== null) {
            $size = @getimagesizefromstring($bytes);

            return is_array($size) && $size[0] > 0 && $size[1] > 0 ? $mime : null;
        }
        // Drawing programs write a plain doctype line. One with entities of its own (`[`) stays refused.
        $element = PartXml::simple(preg_replace('~<!DOCTYPE\s[^<>\[]*>~i', '', $bytes, 1));
        $svg = $element === false ? null : dom_import_simplexml($element);

        return $svg !== null && $svg->localName === 'svg' && in_array($svg->namespaceURI, [null, '', 'http://www.w3.org/2000/svg'], true)
            ? 'image/svg+xml' : null;
    }
}
