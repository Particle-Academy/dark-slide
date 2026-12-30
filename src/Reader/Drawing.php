<?php

declare(strict_types=1);

namespace DarkSlide\Reader;

use SimpleXMLElement;

/** The few DrawingML questions every part of the reader asks. */
final class Drawing
{
    public const NS_A = 'http://schemas.openxmlformats.org/drawingml/2006/main';

    /** The dash names DrawingML has, without `solid`, which is what no dash means. */
    private const DASHES = ['dot', 'dash', 'lgDash', 'dashDot', 'lgDashDot', 'lgDashDotDot', 'sysDash', 'sysDot', 'sysDashDot', 'sysDashDotDot'];

    /** The first direct child of $parent with this a: local name. */
    public static function child(?SimpleXMLElement $parent, string $name): ?SimpleXMLElement
    {
        foreach ($parent?->children(self::NS_A) ?? [] as $child) {
            if ($child->getName() === $name) {
                return $child;
            }
        }

        return null;
    }

    /**
     * An attribute, or '' when it is not there. attributes(), not $node['w']:
     * an element reached through children() looks its attributes up in that
     * namespace.
     */
    public static function attr(?SimpleXMLElement $node, string $name): string
    {
        return $node === null ? '' : (string) ($node->attributes()[$name] ?? '');
    }

    /** A whole number of at most nine digits, or null for anything else. */
    public static function number(?SimpleXMLElement $node, string $name, bool $signed = false): ?int
    {
        $value = self::attr($node, $name);

        return preg_match($signed ? '/^-?[0-9]{1,9}$/D' : '/^[0-9]{1,9}$/D', $value) === 1 ? (int) $value : null;
    }

    /**
     * A `<a:solidFill>` as the deck writes colours: `#RRGGBB`, or
     * `rgba(r,g,b,a)` when it carries an alpha below opaque. The alpha is
     * formatted from the integer (thousandths of a percent), never through a
     * float, so the three engines print the same digits.
     */
    public static function color(?SimpleXMLElement $solidFill): ?string
    {
        $clr = self::child($solidFill, 'srgbClr');
        if ($clr === null) {
            return null;
        }
        $hex = strtoupper(self::attr($clr, 'val'));
        if (preg_match('/^[0-9A-F]{6}$/D', $hex) !== 1) {
            return null;
        }
        $alpha = self::attr(self::child($clr, 'alpha'), 'val');
        $alpha = ctype_digit($alpha) ? (int) $alpha : 100000;
        if ($alpha >= 100000) {
            return '#'.$hex;
        }
        $fraction = rtrim(str_pad((string) $alpha, 5, '0', STR_PAD_LEFT), '0');

        return sprintf('rgba(%d,%d,%d,%s)', hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)), $fraction === '' ? '0' : '0.'.$fraction);
    }

    /**
     * What a shape, a text box or a table cell is filled with, as one colour: a
     * gradient is its first stop and a pattern its foreground, because the deck
     * has no other fill for them. Null when there is none, or none that can be
     * read: a picture, or a colour that cannot be worked out.
     */
    public static function fill(?SimpleXMLElement $properties): ?string
    {
        return self::color(
            self::child($properties, 'solidFill')
            ?? self::child(self::child(self::child($properties, 'gradFill'), 'gsLst'), 'gs')
            ?? self::child(self::child($properties, 'pattFill'), 'fgClr')
        );
    }

    /** The colour, only when it is opaque: for the places that cannot hold a see-through one. */
    public static function opaque(?SimpleXMLElement $solidFill): ?string
    {
        $color = self::color($solidFill);

        return $color !== null && $color[0] === '#' ? $color : null;
    }

    /**
     * A line's dash: `dashed` and `dotted` for the two PowerPoint calls `dash`
     * and `sysDot`, else its own name. Null for a solid line or a name DrawingML
     * does not have.
     */
    public static function dash(?SimpleXMLElement $line): ?string
    {
        $dash = self::attr(self::child($line, 'prstDash'), 'val');

        return in_array($dash, self::DASHES, true) ? (['dash' => 'dashed', 'sysDot' => 'dotted'][$dash] ?? $dash) : null;
    }

    /**
     * A text body's words without their looks: a line for each paragraph and
     * break. A field is the text it shows. Nothing but empty lines is ''.
     */
    public static function text(?SimpleXMLElement $body): string
    {
        $lines = [];
        foreach ($body?->children(self::NS_A) ?? [] as $p) {
            if ($p->getName() !== 'p') {
                continue;
            }
            $line = '';
            foreach ($p->children(self::NS_A) as $child) {
                if (in_array($child->getName(), ['r', 'fld'], true)) {
                    $line .= (string) (self::child($child, 't') ?? '');
                } elseif ($child->getName() === 'br') {
                    $line .= "\n";
                }
            }
            $lines[] = $line;
        }
        $text = implode("\n", $lines);

        return trim($text, "\n") === '' ? '' : $text;
    }
}
