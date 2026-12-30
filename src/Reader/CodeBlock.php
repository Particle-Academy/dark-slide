<?php

declare(strict_types=1);

namespace DarkSlide\Reader;

use DarkSlide\Helpers\SyntaxHighlighter;
use DarkSlide\Writer\PptxWriter;
use SimpleXMLElement;

/**
 * A code block, recognised by the note the writer leaves on the shape (see
 * {@see PptxWriter::CODE_EXT_URI}) AND by its looks: the note alone would turn a
 * box someone has since rewritten in PowerPoint back into code.
 *
 * The words are highlighted again in the recorded language. Only when that gives
 * the very runs the file holds, in the same colours, one size and the mono face,
 * on the writer's own background, is it still our block. Anything else is an
 * ordinary text box, and reads as one.
 */
final class CodeBlock
{
    private const BACKGROUND = '#0F172A';

    /** Highlighting takes longer than its input is long, so both are bounded. */
    private const MAX_LINE = 5000;

    private const MAX_LANGUAGE = 64;

    /**
     * @param  int  $budget  how many more characters this read may highlight; reduced by what was used
     * @return array{code: string, language?: string, style: array{fontSize: int|float}}|null
     */
    public static function read(SimpleXMLElement $sp, ?SimpleXMLElement $spPr, ?SimpleXMLElement $body, string $mono, int &$budget): ?array
    {
        $note = self::note($sp);
        if ($note === null || $body === null || Drawing::color(Drawing::child($spPr, 'solidFill')) !== self::BACKGROUND) {
            return null;
        }
        $language = Drawing::attr($note, 'language');
        if (strlen($language) > self::MAX_LANGUAGE) {
            return null;
        }

        $lines = [];
        $size = null;
        foreach ($body->children(Drawing::NS_A) as $p) {
            if ($p->getName() !== 'p') {
                continue;
            }
            $line = '';
            $runs = [];
            foreach ($p->children(Drawing::NS_A) as $child) {
                if ($child->getName() === 'pPr') {
                    continue;
                }
                if (! in_array($child->getName(), ['r', 'endParaRPr'], true)) {
                    return null;
                }
                $rPr = $child->getName() === 'r' ? Drawing::child($child, 'rPr') : $child;
                $sz = Drawing::number($rPr, 'sz');
                $size ??= $sz;
                if ($sz === null || $sz !== $size) {
                    return null;
                }
                if ($child->getName() === 'endParaRPr') {
                    continue;
                }
                if (Drawing::attr($rPr, 'b') . Drawing::attr($rPr, 'i') . Drawing::attr($rPr, 'u') !== '' || Drawing::attr(Drawing::child($rPr, 'latin'), 'typeface') !== $mono) {
                    return null;
                }
                $text = (string) (Drawing::child($child, 't') ?? '');
                $line .= $text;
                $runs[] = [$text, Drawing::color(Drawing::child($rPr, 'solidFill'))];
            }
            $budget -= strlen($line);
            if (strlen($line) > self::MAX_LINE || $budget < 0 || $runs !== self::highlighted($line, $language)) {
                return null;
            }
            $lines[] = $line;
        }
        if ($size === null) {
            return null;
        }

        return [
            'code' => implode("\n", $lines),
            ...($language !== '' ? ['language' => $language] : []),
            'style' => ['fontSize' => Pixels::fromHundredths($size)],
        ];
    }

    /** @return list<array{string, string}> the runs the writer makes of a line: text and colour */
    private static function highlighted(string $line, string $language): array
    {
        $runs = [];
        foreach (SyntaxHighlighter::tokenize($line, $language === '' ? null : $language) as $token) {
            if ($token['text'] !== '') {
                $runs[] = [$token['text'], '#' . SyntaxHighlighter::colorFor($token['kind'])];
            }
        }

        return $runs;
    }

    private static function note(SimpleXMLElement $sp): ?SimpleXMLElement
    {
        $sp->registerXPathNamespace('p', 'http://schemas.openxmlformats.org/presentationml/2006/main');
        foreach ($sp->xpath('p:nvSpPr/p:nvPr/p:extLst/p:ext') ?: [] as $ext) {
            if ((string) $ext['uri'] === PptxWriter::CODE_EXT_URI) {
                foreach ($ext->children(PptxWriter::NS_DARK_SLIDE) as $child) {
                    if ($child->getName() === 'code') {
                        return $child;
                    }
                }
            }
        }

        return null;
    }
}
