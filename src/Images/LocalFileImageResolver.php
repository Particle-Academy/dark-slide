<?php

declare(strict_types=1);

namespace DarkSlide\Images;

use DarkSlide\ImageResolver;

/**
 * Resolve `file://…` and bare/relative path `src`s from the local filesystem,
 * confined to the resolved base directory when one is supplied. Only picture
 * bytes are returned. An empty base explicitly trusts local folders; use a
 * base directory for documents you did not write. Other schemes are ignored.
 */
final class LocalFileImageResolver implements ImageResolver
{
    public function __construct(private string $baseDir = '') {}

    public function resolve(string $src): ?string
    {
        $picture = LocalImageSource::read($src, $this->baseDir === '' ? true : $this->baseDir);

        return $picture['bytes'] ?? null;
    }
}
