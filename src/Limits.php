<?php

declare(strict_types=1);

namespace DarkSlide;

use DarkSlide\Exceptions\ArchiveRefused;

/**
 * Every limit a read keeps to, with its default: the `limits` option of
 * {@see Agent::read()}, {@see Agent::write()} and {@see Agent::convertTemplate()}.
 *
 * They bound what an untrusted file can make a read do. Raise one for files you
 * trust, lower one to be stricter. Lengths of text are UTF-8 bytes.
 */
final class Limits
{
    /** Past any of these the whole file is refused with `ArchiveRefused('archive_limit')`. At least 1. */
    public const ARCHIVE = [
        'maxArchiveBytes' => 67108864, 'maxEntries' => 16384, 'maxPartBytes' => 67108864,
        'maxExpandedBytes' => 268435456, 'maxCompressionRatio' => 1000,
        // On one XML element, namespace declarations included.
        'maxAttributes' => 256,
        // The namespace declarations in scope, added up over the elements and attributes of a file.
        'maxNamespaceLookups' => 250_000_000,
    ];

    /** Past any of these the thing it bounds is left out or read as something simpler; the rest is read. 0 allows none. */
    public const CONTENT = [
        // Groups inside groups; members of a deeper one are left out.
        'maxGroupDepth' => 32,
        // A longer link is left out, by the writer too.
        'maxLinkLength' => 8192,
        // Code is highlighted again to check that it is code, which takes longer
        // than it is long. Past these a code block reads as text.
        'maxCodeCharacters' => 500000, // in the whole file
        'maxCodeLineLength' => 5000,
        'maxCodeLanguageLength' => 64,
        // Chart points a file claims to have but does not hold, in the whole file.
        'maxBlankChartPoints' => 100000,
        // Levels of a slide's animation list searched below a click.
        'maxAnimationDepth' => 4,
    ];

    /**
     * The limits to use: the defaults with the `limits` of $options over them. A
     * name that is not one of them, or a value that is not a whole number, is
     * refused with `ArchiveRefused('archive_limits')`, so a typing mistake
     * cannot leave a file unbounded.
     *
     * @param  array<string, mixed>  $options
     * @return array<string, int>
     */
    public static function from(array $options): array
    {
        $limits = $options['limits'] ?? [];
        if (! is_array($limits)) {
            throw new ArchiveRefused('archive_limits');
        }
        foreach ($limits as $name => $value) {
            $least = isset(self::ARCHIVE[$name]) ? 1 : (isset(self::CONTENT[$name]) ? 0 : null);
            if ($least === null || ! is_int($value) || $value < $least) {
                throw new ArchiveRefused('archive_limits');
            }
        }

        return $limits + self::ARCHIVE + self::CONTENT;
    }

    /**
     * Those of them that bound the archive.
     *
     * @param  array<string, int>  $limits
     * @return array<string, int>
     */
    public static function archive(array $limits): array
    {
        return array_intersect_key($limits, self::ARCHIVE);
    }
}
