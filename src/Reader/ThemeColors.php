<?php

declare(strict_types=1);

namespace DarkSlide\Reader;

use DOMElement;
use DOMXPath;
use SimpleXMLElement;

/**
 * Colours a file names rather than states, made plain: `accent1` through the
 * slide's colour map and its theme, a system colour by the value the file gives
 * for it, and any of them (or a stated colour) made lighter, darker or
 * see-through on the spot.
 *
 * They are put into the parsed part as the plain `<a:srgbClr>` the rest of the
 * reader knows. One that cannot be worked out stays as it was: a name the theme
 * has not, a change other than the ones below, or a placeholder (`phClr`) for the
 * colour of whatever refers to it.
 */
final class ThemeColors
{
    /** @param array<string, string> $slots the theme's colours, RRGGBB by slot name */
    private function __construct(private readonly array $slots) {}

    /** @param SimpleXMLElement|null $theme a theme part, or null when there is none to read */
    public static function of(?SimpleXMLElement $theme): self
    {
        $slots = [];
        foreach (Drawing::child(Drawing::child($theme, 'themeElements'), 'clrScheme')?->children(Drawing::NS_A) ?? [] as $slot) {
            foreach ($slot->children(Drawing::NS_A) as $color) {
                $hex = self::stated($color->getName(), Drawing::attr($color, 'val'), Drawing::attr($color, 'lastClr'));
                if ($hex !== null) {
                    $slots[$slot->getName()] = $hex;
                }
                break;
            }
        }

        return new self($slots);
    }

    /**
     * What each colour name stands for, from a `clrMap` or an override of it.
     *
     * @return array<string, string>
     */
    public static function map(?SimpleXMLElement $node): array
    {
        $map = [];
        foreach ($node?->attributes() ?? [] as $name => $slot) {
            $map[$name] = (string) $slot;
        }

        return $map;
    }

    /**
     * Make every colour under $root plain.
     *
     * @param  array<string, string>  $map  {@see map()}
     */
    public function resolve(SimpleXMLElement $root, array $map): void
    {
        $dom = dom_import_simplexml($root)->ownerDocument;
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('a', Drawing::NS_A);
        foreach (iterator_to_array($xpath->query('//a:schemeClr | //a:sysClr | //a:srgbClr[*[not(self::a:alpha)]]')) as $node) {
            $hex = $this->plain($node, $map);
            if ($hex === null) {
                continue;
            }
            $plain = $dom->createElementNS(Drawing::NS_A, 'a:srgbClr');
            $plain->setAttribute('val', $hex);
            foreach ($node->childNodes as $child) {
                if ($child instanceof DOMElement && $child->localName === 'alpha') {
                    $plain->appendChild($child->cloneNode());
                }
            }
            $node->parentNode->replaceChild($plain, $node);
        }
    }

    /** @param array<string, string> $map */
    private function plain(DOMElement $node, array $map): ?string
    {
        $name = $node->getAttribute('val');
        if ($node->localName === 'schemeClr') {
            $hex = $this->slots[in_array($name, ['dk1', 'lt1', 'dk2', 'lt2'], true) ? $name : ($map[$name] ?? '')] ?? null;
        } else {
            $hex = self::stated($node->localName, $name, $node->getAttribute('lastClr'));
        }
        if ($hex === null) {
            return null;
        }
        $rgb = array_map(static fn (string $pair): float => hexdec($pair) / 255, str_split($hex, 2));
        foreach ($node->childNodes as $change) {
            if (! $change instanceof DOMElement || $change->localName === 'alpha') {
                continue;
            }
            if (preg_match('/^-?[0-9]{1,9}$/D', $change->getAttribute('val')) !== 1) {
                return null;
            }
            $by = (int) $change->getAttribute('val') / 100000;
            $rgb = match ($change->localName) {
                'lumMod' => self::lighter($rgb, $by, 0.0),
                'lumOff' => self::lighter($rgb, 1.0, $by),
                // Mixed with white or with black, as light is: not by the numbers.
                'tint' => array_map(static fn (float $c): float => self::toScreen(self::toLight($c) * $by + 1 - $by), $rgb),
                'shade' => array_map(static fn (float $c): float => self::toScreen(self::toLight($c) * $by), $rgb),
                default => null,
            };
            if ($rgb === null) {
                return null;
            }
        }

        return vsprintf('%02X%02X%02X', array_map(static fn (float $c): int => (int) floor(max(0.0, min(1.0, $c)) * 255 + 0.5), $rgb));
    }

    private static function stated(string $kind, string $val, string $lastClr): ?string
    {
        $hex = strtoupper(match ($kind) {
            'srgbClr' => $val,
            'sysClr' => $lastClr,
            default => '',
        });

        return preg_match('/^[0-9A-F]{6}$/D', $hex) === 1 ? $hex : null;
    }

    /**
     * The colour with its lightness (the L of HSL) times $times plus $plus, and
     * its hue and saturation kept.
     *
     * @param  array{float, float, float}  $rgb
     * @return array{float, float, float}
     */
    private static function lighter(array $rgb, float $times, float $plus): array
    {
        [$r, $g, $b] = $rgb;
        $max = max($r, $g, $b);
        $min = min($r, $g, $b);
        $range = $max - $min;
        $light = ($max + $min) / 2;
        $target = max(0.0, min(1.0, $light * $times + $plus));
        $room = 1 - abs(2 * $light - 1);
        if ($range <= 0.0 || $room <= 0.0) {
            return [$target, $target, $target];
        }
        $saturation = $range / $room;
        $spread = $saturation * (1 - abs(2 * $target - 1));

        // Each channel keeps its place between the least and the most.
        return array_map(static fn (float $c): float => $target + (($c - $min) / $range - 0.5) * $spread, [$r, $g, $b]);
    }

    private static function toLight(float $c): float
    {
        return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    }

    private static function toScreen(float $c): float
    {
        $c = max(0.0, min(1.0, $c));

        return $c <= 0.0031308 ? $c * 12.92 : 1.055 * $c ** (1 / 2.4) - 0.055;
    }
}
