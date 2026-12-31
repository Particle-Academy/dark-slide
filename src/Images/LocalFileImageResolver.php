<?php

declare(strict_types=1);

namespace DarkSlide\Images;

use DarkSlide\ImageResolver;

/**
 * Resolve `file://…` and bare/relative path `src`s from the local filesystem,
 * optionally rooted at a base directory. Schemed URLs (http, s3, asset, …) are
 * left to other resolvers / the built-in handling.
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
