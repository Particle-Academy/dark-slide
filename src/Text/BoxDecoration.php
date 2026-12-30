<?php

declare(strict_types=1);

namespace DarkSlide\Text;

use DarkSlide\Helpers\Color;
use DarkSlide\Helpers\DesignUnits;
use DarkSlide\Helpers\Emu;
use DarkSlide\Helpers\Xml;

/**
 * The box a text element lives in: its fill, its outline, its corner radius,
 * its insets — and the left accent bar that makes a callout a callout.
 *
 * ## Why the accent bar is a gradient
 *
 * DrawingML has no per-side border on a shape: `<a:ln>` is all four sides or
 * none. So a coloured bar down one edge has always meant a second shape
 * underneath, which pushes the z-ordering and the geometry onto whoever is
 * authoring the deck — and an agent emitting three elements that have to line
 * up is three chances to get it wrong.
 *
 * `<a:gradFill>` with two stops at ADJACENT positions is a hard edge, not a
 * blend. Four stops therefore paint a bar and a flat tint in a single shape,
 * with no extra element, no z-order and no second shape id for the animation
 * builder to renumber. Verified rendering before it was designed in.
 */
final class BoxDecoration
{
    /** Gap between the accent bar and the text when nothing says otherwise. */
    public const ACCENT_GUTTER_PT = 8.0;

    /**
     * The `<p:spPr>` interior: geometry, fill and line, in schema order.
     *
     * @param  array<string, mixed>  $style
     */
    public static function spPr(array $style, int $widthEmu, int $heightEmu, array $theme = []): string
    {
        return self::geometry($style, $widthEmu, $heightEmu, $theme) . self::fill($style, $widthEmu, $theme) . self::line($style, $theme);
    }

    /** @param array<string, mixed> $style */
    public static function hasDecoration(array $style): bool
    {
        return isset($style['fill']) || isset($style['accentBar']) || isset($style['border']) || isset($style['radius']);
    }

    /**
     * @param  array<string, mixed>  $style
     * @param  array<string, mixed>  $theme
     */
    private static function geometry(array $style, int $widthEmu, int $heightEmu, array $theme = []): string
    {
        $radius = $style['radius'] ?? null;
        if (! is_numeric($radius) || (float) $radius <= 0) {
            return '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>';
        }

        return self::roundRectGeometry((float) $radius, $widthEmu, $heightEmu, $theme);
    }

    /**
     * A `roundRect` whose corners have the given radius, in design pixels.
     *
     * DrawingML defines the corner radius as `min(w, h) * adj / 100000`, with
     * `adj` pinned to 0..50000 (so 50000 is a pill). Read off LibreOffice's own
     * preset table, `share/filter/oox-drawingml-cs-presets`, whose roundRect
     * equations are `pin(0, adj, 50000)`, `min(logwidth, logheight)` and
     * `?1 * ?0 / 100000`. This used to divide by HALF the shorter side, which
     * drew every corner at twice the radius asked for.
     *
     * Shared by decorated text boxes and `rounded-rect` shapes, so the two cannot
     * disagree about what a radius means.
     *
     * @param  array<string, mixed>  $theme
     */
    public static function roundRectGeometry(float $radiusPx, int $widthEmu, int $heightEmu, array $theme = []): string
    {
        return '<a:prstGeom prst="roundRect"><a:avLst><a:gd name="adj" fmla="val ' . self::roundRectAdjust($radiusPx, $widthEmu, $heightEmu, $theme) . '"/></a:avLst></a:prstGeom>';
    }

    /**
     * That radius as the shape's `adj`: a share of the shorter side.
     *
     * @param  array<string, mixed>  $theme
     */
    public static function roundRectAdjust(float $radiusPx, int $widthEmu, int $heightEmu, array $theme = []): int
    {
        $shorter = max(1, min($widthEmu, $heightEmu));

        return max(0, min(50000, (int) round(Emu::fromPt(DesignUnits::toPt($radiusPx, $theme)) / $shorter * 100000)));
    }

    /**
     * Where the bar ends, in 100000ths of the box's width.
     *
     * @param  array<string, mixed>  $bar
     * @param  array<string, mixed>  $theme
     */
    public static function accentStop(array $bar, int $widthEmu, array $theme = []): int
    {
        $barEmu = Emu::fromPt(self::barWidthPt($bar, $theme));
        $pos = $widthEmu > 0 ? (int) round($barEmu / $widthEmu * 100000) : 1000;

        return max(1, min(99998, $pos));
    }

    /**
     * The inset that clears the bar, when the box states no padding.
     *
     * @param  array<string, mixed>  $bar
     * @param  array<string, mixed>  $theme
     */
    public static function accentInsetEmu(array $bar, array $theme = []): int
    {
        return Emu::fromPt(self::barWidthPt($bar, $theme) + self::ACCENT_GUTTER_PT);
    }

    /**
     * @param  array<string, mixed>  $style
     * @param  array<string, mixed>  $theme
     */
    private static function fill(array $style, int $widthEmu, array $theme = []): string
    {
        $bar = is_array($style['accentBar'] ?? null) ? $style['accentBar'] : null;
        $hasFill = isset($style['fill']) && ! in_array($style['fill'], [false, 'none', 'transparent'], true);

        if ($bar === null) {
            if (! $hasFill) {
                return '<a:noFill/>';
            }

            return '<a:solidFill>' . Color::srgb(...Color::parse((string) $style['fill'], 'FFFFFF')) . '</a:solidFill>';
        }

        $painted = Color::srgb(Color::parse((string) ($bar['color'] ?? '#8B5CF6'), '8B5CF6')[0]);
        $rest = Color::srgb(...Color::parse($hasFill ? (string) $style['fill'] : '#FFFFFF', 'FFFFFF'));

        $pos = self::accentStop($bar, $widthEmu, $theme);

        $right = ($bar['side'] ?? 'left') === 'right';

        if ($right) {
            $edge = 100000 - $pos;
            $stops = '<a:gs pos="0">' . $rest . '</a:gs>'
                . '<a:gs pos="' . ($edge - 1) . '">' . $rest . '</a:gs>'
                . '<a:gs pos="' . $edge . '">' . $painted . '</a:gs>'
                . '<a:gs pos="100000">' . $painted . '</a:gs>';
        } else {
            $stops = '<a:gs pos="0">' . $painted . '</a:gs>'
                . '<a:gs pos="' . $pos . '">' . $painted . '</a:gs>'
                . '<a:gs pos="' . ($pos + 1) . '">' . $rest . '</a:gs>'
                . '<a:gs pos="100000">' . $rest . '</a:gs>';
        }

        return '<a:gradFill flip="none" rotWithShape="0"><a:gsLst>' . $stops . '</a:gsLst><a:lin ang="0" scaled="0"/></a:gradFill>';
    }

    /**
     * @param  array<string, mixed>  $style
     * @param  array<string, mixed>  $theme
     */
    private static function line(array $style, array $theme = []): string
    {
        $border = $style['border'] ?? null;
        if ($border === null || $border === false || $border === 'none') {
            return '';
        }
        if (! is_array($border)) {
            return '';
        }

        // A stated width is design pixels; the default outline is 1pt.
        $width = isset($border['width']) && is_numeric($border['width']) ? DesignUnits::toPt((float) $border['width'], $theme) : 1.0;
        if ($width <= 0) {
            return '';
        }
        [$hex] = Color::parse((string) ($border['color'] ?? '#CBD5E1'), 'CBD5E1');
        $dash = ($border['style'] ?? 'solid') !== 'solid'
            ? '<a:prstDash val="' . Xml::attr(self::dashName((string) $border['style'])) . '"/>'
            : '';

        return '<a:ln w="' . Emu::fromPt($width) . '"><a:solidFill><a:srgbClr val="' . $hex . '"/></a:solidFill>' . $dash . '</a:ln>';
    }

    /** What DrawingML calls a dash: `dashed` and `dotted` are its `dash` and `sysDot`; any other name is its own. */
    public static function dashName(string $style): string
    {
        return ['dashed' => 'dash', 'dotted' => 'sysDot'][$style] ?? $style;
    }

    /**
     * `lIns`/`tIns`/`rIns`/`bIns` for the text body, or an empty string when
     * the element says nothing — decks that predate this keep their bytes.
     *
     * An accent bar with no explicit padding gets a left inset wide enough to
     * clear it, because text printed on top of the bar is the obvious way for
     * this feature to look broken.
     *
     * @param  array<string, mixed>  $style
     * @param  array<string, mixed>  $theme
     */
    public static function bodyInsets(array $style, array $theme = []): string
    {
        $padding = $style['padding'] ?? null;
        $bar = is_array($style['accentBar'] ?? null) ? $style['accentBar'] : null;

        if ($padding === null && $bar === null) {
            return '';
        }

        // PowerPoint's own defaults, in points, which is what an undecorated box uses.
        $sides = ['left' => 7.2, 'right' => 7.2, 'top' => 3.6, 'bottom' => 3.6];

        if ($bar !== null && ($bar['side'] ?? 'left') !== 'right') {
            $sides['left'] = self::barWidthPt($bar, $theme) + self::ACCENT_GUTTER_PT;
        }
        if ($bar !== null && ($bar['side'] ?? 'left') === 'right') {
            $sides['right'] = self::barWidthPt($bar, $theme) + self::ACCENT_GUTTER_PT;
        }

        // Stated padding is design pixels.
        if (is_numeric($padding)) {
            $sides = array_map(fn () => DesignUnits::toPt((float) $padding, $theme), $sides);
        } elseif (is_array($padding)) {
            foreach ($sides as $side => $_) {
                if (isset($padding[$side]) && is_numeric($padding[$side])) {
                    $sides[$side] = DesignUnits::toPt((float) $padding[$side], $theme);
                }
            }
        }

        return self::insetAttributes($sides);
    }

    /**
     * The accent bar's width in points: a stated width is design pixels, the
     * default bar is 4pt.
     *
     * @param  array<string, mixed>  $bar
     * @param  array<string, mixed>  $theme
     */
    private static function barWidthPt(array $bar, array $theme): float
    {
        return isset($bar['width']) && is_numeric($bar['width'])
            ? DesignUnits::toPt((float) $bar['width'], $theme)
            : 4.0;
    }

    /** @param array<string, float> $sides */
    private static function insetAttributes(array $sides): string
    {
        return ' lIns="' . Emu::fromPt($sides['left']) . '"'
            . ' tIns="' . Emu::fromPt($sides['top']) . '"'
            . ' rIns="' . Emu::fromPt($sides['right']) . '"'
            . ' bIns="' . Emu::fromPt($sides['bottom']) . '"';
    }
}
