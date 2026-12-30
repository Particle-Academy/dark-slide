<?php

declare(strict_types=1);

namespace DarkSlide\Reader;

use DarkSlide\Helpers\DesignUnits;
use DarkSlide\Helpers\Emu;

/**
 * Lengths of a file as design pixels, on the 1920 canvas the reader reports.
 */
final class Pixels
{
    /** One design pixel, in hundredths of a point. */
    public const HUNDREDTHS = 37.5;

    /** One design pixel, in EMU. */
    public const EMU = 4762.5;

    /** From hundredths of a point, the unit of type sizes and of the space around them. */
    public static function fromHundredths(int $value): int|float
    {
        return self::simplest($value, self::HUNDREDTHS, 2, static fn (float $px): int => Emu::hundredthsOfPoint(DesignUnits::toPt($px, [])), $value);
    }

    /** From EMU, the unit of everything else. */
    public static function fromEmu(int $value, int $decimals = 2): int|float
    {
        return self::simplest($value, self::EMU, $decimals, static fn (float $px): int => Emu::fromPt(DesignUnits::toPt($px, [])), $value);
    }

    /**
     * $value in units of $per, as the shortest decimal the writer turns into
     * $target again: a size of 29 comes back as 29, not as the 29.01 that the
     * rounded number in the file is nearest to. When none of up to $decimals
     * places does, the nearest there is.
     *
     * @param  callable(float): int  $writes  what the writer makes of a candidate
     */
    public static function simplest(int|float $value, float $per, int $decimals, callable $writes, int $target): int|float
    {
        $candidate = 0.0;
        for ($places = 0; $places <= $decimals; $places++) {
            $scale = 10 ** $places;
            $candidate = floor(abs($value) * $scale / $per + 0.5) / $scale;
            if ($value < 0) {
                $candidate = -$candidate;
            }
            if ($writes($candidate) === $target) {
                break;
            }
        }

        return self::whole($candidate);
    }

    /** An int when it is whole, so 88 reads as 88, not 88.0. */
    public static function whole(int|float $v): int|float
    {
        return $v == floor($v) ? (int) $v : $v;
    }
}
