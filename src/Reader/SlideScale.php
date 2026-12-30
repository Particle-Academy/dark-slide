<?php

declare(strict_types=1);

namespace DarkSlide\Reader;

use DarkSlide\Helpers\Emu;
use DOMElement;
use DOMXPath;
use SimpleXMLElement;

/**
 * Lengths of a slide that is not 10 inches wide, in proportion to one that is.
 *
 * A deck states every length on a canvas 1920 wide, whatever the slide it came
 * from, and the writer's slide is always 10 inches wide. So 18pt on PowerPoint's
 * 13.33 inch slide is 13.5pt here: the same share of the slide. Places and sizes
 * of elements need none of this, because they are read as shares.
 */
final class SlideScale
{
    /** The attributes that hold a length and are read as one, by element. */
    private const LENGTHS = [
        'rPr' => ['sz', 'spc'], 'endParaRPr' => ['sz', 'spc'], 'spcPts' => ['val'],
        'ln' => ['w'], 'lnL' => ['w'], 'lnR' => ['w'], 'lnT' => ['w'], 'lnB' => ['w'],
        'bodyPr' => ['lIns', 'rIns', 'tIns', 'bIns'], 'tcPr' => ['marL', 'marR', 'marT', 'marB'],
        'tr' => ['h'],
    ];

    /** What DrawingML means by a length that is not there. */
    private const UNSTATED = [
        'w' => '9525',
        'lIns' => '91440', 'rIns' => '91440', 'tIns' => '45720', 'bIns' => '45720',
        'marL' => '91440', 'marR' => '91440', 'marT' => '45720', 'marB' => '45720',
    ];

    /** Rewrite the lengths of a parsed slide $width EMU wide. */
    public static function apply(SimpleXMLElement $slide, int $width): void
    {
        if ($width === Emu::DEFAULT_SLIDE_WIDTH) {
            return;
        }
        $dom = dom_import_simplexml($slide)->ownerDocument;
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('a', Drawing::NS_A);
        // A cell that says nothing about itself still has insets.
        foreach (iterator_to_array($xpath->query('//a:tc[not(a:tcPr)]')) as $cell) {
            $cell->appendChild($dom->createElementNS(Drawing::NS_A, 'a:tcPr'));
        }
        foreach (iterator_to_array($xpath->query('//a:' . implode('|//a:', array_keys(self::LENGTHS)))) as $node) {
            /** @var DOMElement $node */
            foreach (self::LENGTHS[$node->localName] as $name) {
                $value = $node->hasAttribute($name) ? $node->getAttribute($name) : (self::UNSTATED[$name] ?? '');
                if (preg_match('/^-?[0-9]{1,9}$/D', $value) === 1) {
                    $node->setAttribute($name, (string) self::scaled((int) $value, $width));
                }
            }
        }
    }

    /** At most nine digits, like any number the reader takes. */
    private static function scaled(int $value, int $width): int
    {
        $size = (int) min(999999999.0, floor((float) abs($value) * (float) Emu::DEFAULT_SLIDE_WIDTH / (float) $width + 0.5));

        return $value < 0 ? -$size : $size;
    }
}
