<?php

declare(strict_types=1);

namespace DarkSlide\Reader;

use DarkSlide\Text\BoxDecoration;
use SimpleXMLElement;

/**
 * The box around a text element, as the deck's `style` states it: the inverse of
 * {@see BoxDecoration}. Each part is read only when the writer would paint the
 * same thing again; a see-through outline, for one, has no way to be stated and
 * is left out.
 */
final class TextBox
{
    private const DEFAULT_ADJ = 16667;

    private const DEFAULT_INSETS = ['left' => 91440, 'right' => 91440, 'top' => 45720, 'bottom' => 45720];

    /**
     * @param  int  $width  the box, in the units the writer will write it in
     * @return array<string, mixed>
     */
    public static function style(?SimpleXMLElement $spPr, ?SimpleXMLElement $bodyPr, int $width, int $height): array
    {
        $style = [];
        $geometry = Drawing::attr(Drawing::child($spPr, 'prstGeom'), 'prst');
        $insets = self::DEFAULT_INSETS;
        // On any other outline a fill would come back as a filled rectangle.
        if (in_array($geometry, ['', 'rect', 'roundRect'], true)) {
            $fill = Drawing::fill($spPr);
            if ($fill !== null) {
                $style['fill'] = $fill;
            }
            $bar = self::accentBar(Drawing::child($spPr, 'gradFill'), $width);
            if ($bar !== null) {
                [$style['accentBar'], $style['fill']] = $bar;
                $insets[$style['accentBar']['side'] ?? 'left'] = BoxDecoration::accentInsetEmu($style['accentBar']);
            }
            $radius = self::radius($spPr, $width, $height);
            if ($radius !== null && $radius > 0) {
                $style['radius'] = $radius;
            }
            $border = self::border(Drawing::child($spPr, 'ln'));
            if ($border !== null) {
                $style['border'] = $border;
            }
        }
        $padding = self::padding($bodyPr, $insets);
        if ($padding !== null) {
            $style['padding'] = $padding;
        }

        return $style;
    }

    /** The corner radius of a rounded rectangle in design pixels, or null for any other shape. */
    public static function radius(?SimpleXMLElement $spPr, int $width, int $height): int|float|null
    {
        $geometry = Drawing::child($spPr, 'prstGeom');
        if (Drawing::attr($geometry, 'prst') !== 'roundRect') {
            return null;
        }
        $adj = self::DEFAULT_ADJ;
        foreach (Drawing::child($geometry, 'avLst')?->children(Drawing::NS_A) ?? [] as $guide) {
            if (Drawing::attr($guide, 'name') === 'adj' && preg_match('/^val ([0-9]{1,9})$/D', Drawing::attr($guide, 'fmla'), $m) === 1) {
                $adj = min(50000, (int) $m[1]);
            }
        }

        return Pixels::simplest(
            max(1, min($width, $height)) * $adj / 100000,
            Pixels::EMU,
            4,
            static fn (float $px): int => BoxDecoration::roundRectAdjust($px, $width, $height),
            $adj,
        );
    }

    /**
     * The text insets, where they are not what a box without any has: one number
     * when all four agree, else the sides that differ.
     *
     * @param  array<string, int>  $defaults  EMU, per side
     * @return int|float|array<string, int|float>|null
     */
    public static function padding(?SimpleXMLElement $bodyPr, array $defaults = self::DEFAULT_INSETS): int|float|array|null
    {
        $sides = [];
        foreach (['left' => 'lIns', 'right' => 'rIns', 'top' => 'tIns', 'bottom' => 'bIns'] as $side => $attribute) {
            $sides[$side] = Drawing::number($bodyPr, $attribute) ?? self::DEFAULT_INSETS[$side];
        }

        return self::sides($sides, $defaults);
    }

    /**
     * @param  array<string, int>  $sides
     * @param  array<string, int>  $defaults
     * @return int|float|array<string, int|float>|null
     */
    public static function sides(array $sides, array $defaults = self::DEFAULT_INSETS): int|float|array|null
    {
        if ($sides === $defaults) {
            return null;
        }
        if (count(array_unique($sides)) === 1) {
            return Pixels::fromEmu($sides['left'], 4);
        }
        $out = [];
        foreach ($sides as $side => $emu) {
            if ($emu !== $defaults[$side]) {
                $out[$side] = Pixels::fromEmu($emu, 4);
            }
        }

        return $out;
    }

    /** @return array{width: int|float, color: string, style?: string}|null */
    private static function border(?SimpleXMLElement $line): ?array
    {
        $color = Drawing::opaque(Drawing::child($line, 'solidFill'));
        // A line that states no width is DrawingML's 9525; one of 0 is a hairline,
        // which the deck cannot ask for: a width of 0 there is no line at all.
        $width = Drawing::attr($line, 'w') === '' ? 9525 : Drawing::number($line, 'w');
        if ($color === null || $width === null || $width === 0) {
            return null;
        }
        $dash = Drawing::dash($line);

        return ['width' => Pixels::fromEmu($width, 4), 'color' => $color, ...($dash !== null ? ['style' => $dash] : [])];
    }

    /**
     * An accent bar and the colour beside it: the writer paints both as one
     * gradient whose four stops leave a hard edge, across the box from the left.
     * Which side is the bar is not stated, so it is the narrower one.
     *
     * @return array{0: array{color: string, width?: int|float, side?: string}, 1: string}|null
     */
    private static function accentBar(?SimpleXMLElement $gradient, int $width): ?array
    {
        $across = Drawing::child($gradient, 'lin');
        if ($across === null || Drawing::attr($across, 'ang') !== '0' || Drawing::attr($gradient, 'rotWithShape') !== '0') {
            return null;
        }
        $stops = [];
        foreach (Drawing::child($gradient, 'gsLst')?->children(Drawing::NS_A) ?? [] as $stop) {
            $stops[] = [Drawing::number($stop, 'pos'), Drawing::color($stop)];
        }
        if (count($stops) !== 4 || in_array(null, array_merge(...$stops), true)) {
            return null;
        }
        [[$start, $left], [$edge, $leftEnd], [$next, $rightStart], [$end, $right]] = $stops;
        if ($start !== 0 || $end !== 100000 || $next !== $edge + 1 || $left !== $leftEnd || $right !== $rightStart || $edge < 1) {
            return null;
        }

        $onRight = $edge >= 50000;
        $share = $onRight ? 100000 - $next : $edge;
        $bar = ['color' => $onRight ? $right : $left];
        // Only what is beside it may be see-through; the writer's bar is solid.
        if ($bar['color'][0] !== '#') {
            return null;
        }
        if ($share !== BoxDecoration::accentStop([], $width)) {
            $bar['width'] = Pixels::simplest(
                $width * $share / 100000,
                Pixels::EMU,
                4,
                static fn (float $px): int => BoxDecoration::accentStop(['width' => $px], $width),
                $share,
            );
        }
        if ($onRight) {
            $bar['side'] = 'right';
        }

        return [$bar, $onRight ? $left : $right];
    }
}
