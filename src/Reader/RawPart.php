<?php

declare(strict_types=1);

namespace DarkSlide\Reader;

/**
 * Looks things up in a part's text without parsing it.
 *
 * One pattern for a whole tag, `<name[^>]*attribute="…"`, starts over at every
 * `<name` in the text, so a part that repeats the tag without the attribute takes
 * quadratic time. These walk the text once.
 *
 * @internal
 */
final class RawPart
{
    /** The first `<name …>`, or null when there is none or it is never closed. */
    public static function tag(string $xml, string $name): ?string
    {
        if (preg_match('/<' . $name . '\b[^>]*/', $xml, $m, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }
        [$tag, $at] = $m[0];

        return substr($xml, $at + strlen($tag), 1) === '>' ? $tag . '>' : null;
    }

    /** An attribute as written, of the first `<name …>` that states it. */
    public static function attribute(string $xml, string $name, string $attribute): ?string
    {
        preg_match_all('/<' . $name . '\b[^>]*/', $xml, $tags, PREG_OFFSET_CAPTURE);
        foreach ($tags[0] as [$tag, $at]) {
            if (preg_match('/^.*\b' . $attribute . '="/s', $tag, $m) !== 1) {
                continue;
            }
            $from = $at + strlen($m[0]);
            $end = strpos($xml, '"', $from);

            return $end === false ? null : substr($xml, $from, $end - $from);
        }

        return null;
    }

    /** @return list<string> what stands between each pair of these two tags */
    public static function between(string $xml, string $open, string $close): array
    {
        $out = [];
        $at = 0;
        while (($from = strpos($xml, $open, $at)) !== false) {
            $from += strlen($open);
            $end = strpos($xml, $close, $from);
            if ($end === false) {
                break;
            }
            $out[] = substr($xml, $from, $end - $from);
            $at = $end + strlen($close);
        }

        return $out;
    }
}
