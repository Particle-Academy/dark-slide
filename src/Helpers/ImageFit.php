<?php

declare(strict_types=1);

namespace DarkSlide\Helpers;

/**
 * How a picture sits in its box: the arithmetic the writer uses to place it and
 * the reader uses to recognise it again. One copy, because `cover` is only
 * recognisable by doing exactly what the writer did.
 *
 * @internal
 */
final class ImageFit
{
    /**
     * How far a box may be from the picture's own proportions and still count as
     * having them, in EMU: a tenth of a point. Programs store whole EMU, or whole
     * hundredths of a millimetre, so a picture nobody stretched is rarely exact.
     */
    private const SAME_SHAPE_EMU = 1270;

    /**
     * Pixel width and height from a PNG, GIF, JPEG, WebP or BMP header, or null.
     *
     * By hand rather than getimagesizefromstring(), which reads formats the Node
     * and Python engines do not and raises a warning on a damaged file: the
     * reader must give one answer in all three, and quietly.
     *
     * @return array{int, int}|null
     */
    public static function size(string $bytes): ?array
    {
        $n = strlen($bytes);
        $size = null;
        if ($n >= 24 && str_starts_with($bytes, "\x89PNG")) {
            $size = array_values((array) unpack('Nw/Nh', $bytes, 16));
        } elseif ($n >= 10 && str_starts_with($bytes, 'GIF')) {
            $size = array_values((array) unpack('vw/vh', $bytes, 6));
        } elseif ($n >= 4 && str_starts_with($bytes, "\xFF\xD8")) {
            $size = self::jpegSize($bytes, $n);
        } elseif ($n >= 30 && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP') {
            $size = self::webpSize($bytes);
        } elseif ($n >= 26 && str_starts_with($bytes, 'BM')) {
            // Signed: a negative height means the rows run top to bottom.
            [$w, $h] = array_values((array) unpack('Vw/Vh', $bytes, 18));
            $size = [$w, $h >= 0x80000000 ? 0x100000000 - $h : $h];
        }

        return $size !== null && $size[0] > 0 && $size[1] > 0 && $size[0] < 0x80000000 && $size[1] < 0x80000000
            ? [(int) $size[0], (int) $size[1]]
            : null;
    }

    /** @return array{int, int}|null */
    private static function jpegSize(string $bytes, int $n): ?array
    {
        $i = 2;
        while ($i + 9 < $n) {
            if ($bytes[$i] !== "\xFF") {
                $i++;

                continue;
            }
            $marker = ord($bytes[$i + 1]);
            if ($marker >= 0xC0 && $marker <= 0xCF && ! in_array($marker, [0xC4, 0xC8, 0xCC], true)) {
                return [
                    (ord($bytes[$i + 7]) << 8) | ord($bytes[$i + 8]),
                    (ord($bytes[$i + 5]) << 8) | ord($bytes[$i + 6]),
                ];
            }
            $i += 2 + ((ord($bytes[$i + 2]) << 8) | ord($bytes[$i + 3]));
        }

        return null;
    }

    /** @return array{int, int}|null */
    private static function webpSize(string $bytes): ?array
    {
        $at = static function (int $offset, int $length) use ($bytes): int {
            $v = 0;
            for ($i = $length - 1; $i >= 0; $i--) {
                $v = ($v << 8) | ord($bytes[$offset + $i]);
            }

            return $v;
        };

        return match (substr($bytes, 12, 4)) {
            'VP8 ' => [$at(26, 2) & 0x3FFF, $at(28, 2) & 0x3FFF],
            'VP8L' => [($at(21, 4) & 0x3FFF) + 1, (($at(21, 4) >> 14) & 0x3FFF) + 1],
            'VP8X' => [$at(24, 3) + 1, $at(27, 3) + 1],
            default => null,
        };
    }

    /**
     * The centre crop that fills a box without stretching, as the insets of an
     * `<a:srcRect>` in thousandths of a percent.
     *
     * @return array{l: int, t: int, r: int, b: int}
     */
    public static function cover(int $boxW, int $boxH, int $imgW, int $imgH): array
    {
        $boxAspect = $boxW / $boxH;
        $imgAspect = $imgW / $imgH;
        if ($imgAspect > $boxAspect) {
            $inset = (int) round((1 - $boxAspect / $imgAspect) / 2 * 100000);

            return ['l' => $inset, 't' => 0, 'r' => $inset, 'b' => 0];
        }
        $inset = $imgAspect < $boxAspect ? (int) round((1 - $imgAspect / $boxAspect) / 2 * 100000) : 0;

        return ['l' => 0, 't' => $inset, 'r' => 0, 'b' => $inset];
    }

    /**
     * Whether a box already has the picture's proportions. Then the picture is
     * neither stretched nor letterboxed in it, and `contain` leaves it alone.
     */
    public static function sameShape(int $boxW, int $boxH, int $imgW, int $imgH): bool
    {
        return abs($imgH * $boxW / $imgW - $boxH) <= self::SAME_SHAPE_EMU
            || abs($imgW * $boxH / $imgH - $boxW) <= self::SAME_SHAPE_EMU;
    }
}
