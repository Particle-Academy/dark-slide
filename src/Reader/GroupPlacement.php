<?php

declare(strict_types=1);

namespace DarkSlide\Reader;

/**
 * Where a member of a group sits on the SLIDE.
 *
 * A group states its own box (off, ext) and the coordinate space its members
 * are written in (chOff, chExt), so a member's numbers mean nothing until every
 * group around it has been applied. The deck has no groups: what comes back is
 * the member, placed where the slide shows it.
 *
 * One case is approximate: a member turned by a quarter inside a group that is
 * stretched unevenly. PowerPoint stretches it along the slide's axes; here its
 * own width and height take the stretch.
 *
 * @internal
 *
 * @phpstan-type Box array{x: int|float, y: int|float, cx: int|float, cy: int|float, rot: int}
 * @phpstan-type Group array{x: int, y: int, cx: int, cy: int, chX: int, chY: int, chCx: int, chCy: int, rot: int, flipH: bool, flipV: bool}
 */
final class GroupPlacement
{
    /** The furthest a coordinate may be from the origin (DrawingML's own bound). */
    private const MAX_EMU = 27273042316900;

    /**
     * @param  Box  $box
     * @param  list<Group>  $groups  outermost first
     * @return array{x: int, y: int, cx: int, cy: int, rot: int}
     */
    public static function place(array $box, array $groups): array
    {
        foreach (array_reverse($groups) as $group) {
            $box = self::within($box, $group);
        }

        return [
            'x' => self::emu($box['x']),
            'y' => self::emu($box['y']),
            'cx' => self::emu($box['cx']),
            'cy' => self::emu($box['cy']),
            'rot' => $box['rot'],
        ];
    }

    /**
     * @param  Box  $box
     * @param  Group  $group
     * @return Box
     */
    private static function within(array $box, array $group): array
    {
        $scaleX = $group['chCx'] > 0 ? $group['cx'] / $group['chCx'] : 1;
        $scaleY = $group['chCy'] > 0 ? $group['cy'] / $group['chCy'] : 1;
        $cx = $box['cx'] * $scaleX;
        $cy = $box['cy'] * $scaleY;
        // The member's middle, measured from the group's middle: mirroring and
        // turning a group both happen around that point.
        $dx = ($box['x'] - $group['chX']) * $scaleX + $cx / 2 - $group['cx'] / 2;
        $dy = ($box['y'] - $group['chY']) * $scaleY + $cy / 2 - $group['cy'] / 2;
        $rot = $box['rot'];
        if ($group['flipH']) {
            $dx = -$dx;
            $rot = -$rot;
        }
        if ($group['flipV']) {
            $dy = -$dy;
            $rot = -$rot;
        }
        [$cos, $sin] = self::turn($group['rot']);

        return [
            'x' => $group['x'] + $group['cx'] / 2 + $dx * $cos - $dy * $sin - $cx / 2,
            'y' => $group['y'] + $group['cy'] / 2 + $dx * $sin + $dy * $cos - $cy / 2,
            'cx' => $cx,
            'cy' => $cy,
            'rot' => ($rot + $group['rot']) % 21600000,
        ];
    }

    /**
     * Cosine and sine of an angle in 60000ths of a degree. Quarter turns are
     * stated rather than computed, so no engine's `cos(90)` leaves a residue.
     *
     * @return array{int|float, int|float}
     */
    private static function turn(int $rot): array
    {
        return match ((($rot % 21600000) + 21600000) % 21600000) {
            0 => [1, 0],
            5400000 => [0, 1],
            10800000 => [-1, 0],
            16200000 => [0, -1],
            default => [cos($rot / 60000 * M_PI / 180), sin($rot / 60000 * M_PI / 180)],
        };
    }

    private static function emu(int|float $v): int
    {
        return (int) max(-self::MAX_EMU, min(self::MAX_EMU, round($v)));
    }
}
