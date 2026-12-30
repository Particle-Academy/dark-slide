<?php

declare(strict_types=1);

namespace DarkSlide\Helpers;

/** What an element's `href` may be. The reader and the writer ask the same question. */
final class Link
{
    private const SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /**
     * Whether a link is http, https, mailto, tel or an address without a scheme.
     * Never one with a control character in it, which a browser drops before it
     * looks at the scheme, or a space before it.
     *
     * @param  int  $maxLength  in bytes
     */
    public static function allowed(string $href, int $maxLength): bool
    {
        if ($href === '' || strlen($href) > $maxLength || preg_match('/^ |[\x00-\x1F\x7F]/', $href) === 1) {
            return false;
        }

        // What stands before the first colon is a scheme unless a path began.
        return preg_match('/^([^:\/?#]*):/', $href, $m) !== 1 || in_array(strtolower($m[1]), self::SCHEMES, true);
    }
}
