<?php

declare(strict_types=1);

namespace DarkSlide\Helpers;

/**
 * Tiny inline-markdown tokenizer. Splits a single paragraph (no newlines)
 * into a list of `(text, flags)` runs that map cleanly onto drawingML's
 * `<a:r>` elements with `<a:rPr>` decoration.
 *
 * Supports:
 *
 *   **bold**       — `b` flag
 *   __bold__       — `b` flag
 *   *italic*       — `i` flag
 *   _italic_       — `i` flag
 *   `code`         — `code` flag (monospace + colored)
 *
 * Combinations are honored (`***bold italic***`, `**bold with `code` inside**`).
 * A marker that does not start or end a span is literal text, so `2 * 3` keeps
 * its star. Which ones do is CommonMark's rule: a span starts at a marker with
 * something other than a space after it, ends at the same marker with something
 * other than a space before it, and `_` does neither inside a word. Two things
 * differ, both to do with what decks hold: `*` does not start a span right after
 * a letter or a digit (`2*3*4` is a product), and a bold span may end after a
 * space (`**Label: **value`).
 *
 * Backslash escapes follow CommonMark: a backslash before any ASCII
 * punctuation character makes that character literal and is removed; a
 * backslash before anything else is a literal backslash. Inside a code span
 * a backslash is always literal.
 *
 * Block-level markdown (headings, lists, blockquotes) is handled by the caller;
 * this tokenizer only deals with inline runs.
 *
 * @phpstan-type InlineRun array{text: string, b: bool, i: bool, code: bool}
 */
final class MarkdownInline
{
    /**
     * Tokenize a single paragraph string into runs.
     *
     * @return list<array{text: string, b: bool, i: bool, code: bool}>
     */
    public static function tokenize(string $text): array
    {
        // Words, code spans and markers, in order. A marker counts for nothing
        // (`turn` 0) until its partner is found.
        $pieces = [];
        $open = ['**' => [], '__' => [], '*' => [], '_' => []];
        $len = strlen($text);
        $buf = '';
        $i = 0;
        while ($i < $len) {
            $c = $text[$i];

            // CommonMark backslash escape: before ASCII punctuation the
            // backslash is dropped and the character is literal, so it can
            // never open or close a span. Before anything else (a letter, a
            // digit, a space, a UTF-8 lead byte, the end of the paragraph)
            // the backslash is itself literal and falls through below. Code
            // spans are sliced raw further down, so nothing is an escape
            // inside one.
            if ($c === '\\' && $i + 1 < $len && self::isAsciiPunctuation($text[$i + 1])) {
                $buf .= $text[$i + 1];
                $i += 2;
                continue;
            }

            // Code spans win: they swallow markers literally.
            if ($c === '`') {
                $end = strpos($text, '`', $i + 1);
                if ($end === false) {
                    // Unmatched, so the rest is plain: a run of its own.
                    $pieces[] = ['text' => $buf, 'code' => false, 'turn' => 0];
                    $pieces[] = ['text' => '', 'code' => false, 'turn' => 0];
                    $buf = substr($text, $i);
                    break;
                }
                $pieces[] = ['text' => $buf, 'code' => false, 'turn' => 0];
                $pieces[] = ['text' => substr($text, $i + 1, $end - $i - 1), 'code' => true, 'turn' => 0];
                $buf = '';
                $i = $end + 1;
                continue;
            }

            if ($c !== '*' && $c !== '_') {
                $buf .= $c;
                $i++;
                continue;
            }

            $marker = ($text[$i + 1] ?? '') === $c ? $c . $c : $c;
            $prev = $i > 0 ? $text[$i - 1] : ' ';
            $i += strlen($marker);
            $next = $text[$i] ?? ' ';
            if ($buf !== '') {
                $pieces[] = ['text' => $buf, 'code' => false, 'turn' => 0];
                $buf = '';
            }
            $at = count($pieces);
            $turn = 0;
            $from = array_key_last($open[$marker]);
            if ($from !== null && $open[$marker][$from] < $at - 1
                && ($marker !== $c || ! self::isSpace($prev))
                && ($c !== '_' || ! self::isWordChar($next))) {
                $pieces[$open[$marker][$from]]['turn'] = 1;
                unset($open[$marker][$from]);
                $turn = -1;
            } elseif (! self::isSpace($next) && ($marker === '**' || ! self::isWordChar($prev))) {
                $open[$marker][] = $at;
            }
            $pieces[] = ['text' => $marker, 'code' => false, 'turn' => $turn];
        }
        $pieces[] = ['text' => $buf, 'code' => false, 'turn' => 0];

        $runs = [];
        $bold = 0;
        $italic = 0;
        $buf = '';
        foreach ($pieces as $piece) {
            // (An empty piece ends the run before it.)
            if (! $piece['code'] && $piece['turn'] === 0 && $piece['text'] !== '') {
                $buf .= $piece['text'];
                continue;
            }
            if ($buf !== '') {
                $runs[] = ['text' => $buf, 'b' => $bold > 0, 'i' => $italic > 0, 'code' => false];
                $buf = '';
            }
            if ($piece['code']) {
                $runs[] = ['text' => $piece['text'], 'b' => $bold > 0, 'i' => $italic > 0, 'code' => true];
            } elseif (strlen($piece['text']) === 2) {
                $bold += $piece['turn'];
            } else {
                $italic += $piece['turn'];
            }
        }
        if ($buf !== '' || $runs === []) {
            $runs[] = ['text' => $buf, 'b' => $bold > 0, 'i' => $italic > 0, 'code' => false];
        }

        return $runs;
    }

    private static function isSpace(string $ch): bool
    {
        return $ch === ' ' || $ch === "\t";
    }

    private static function isWordChar(string $ch): bool
    {
        return preg_match('/[a-zA-Z0-9_]/', $ch) === 1;
    }

    /**
     * CommonMark's ASCII punctuation set: `!` to `/`, `:` to `@`, `[` to
     * `` ` ``, and `{` to `~`. Takes one BYTE; a UTF-8 lead or continuation
     * byte is never in range, so a backslash before non-ASCII stays literal.
     */
    private static function isAsciiPunctuation(string $ch): bool
    {
        $o = ord($ch);

        return ($o >= 33 && $o <= 47)
            || ($o >= 58 && $o <= 64)
            || ($o >= 91 && $o <= 96)
            || ($o >= 123 && $o <= 126);
    }

    /**
     * Detect whether a paragraph starts with a markdown bullet marker.
     * Returns `[isBullet, contentWithoutMarker]`.
     *
     * @return array{0: bool, 1: string}
     */
    public static function bulletPrefix(string $line): array
    {
        if (str_starts_with($line, '- ') || str_starts_with($line, '* ')) {
            return [true, substr($line, 2)];
        }

        return [false, $line];
    }

    /**
     * Detect whether a paragraph starts with a markdown ATX heading marker
     * (`# `, `## `, `### `, …). Returns `[level, contentWithoutMarker]`
     * where level is 1..6, or `[0, $line]` if no heading was found.
     *
     * Only paragraph-leading markers count — `# `s mid-line are passed
     * through as plain text.
     *
     * @return array{0: int, 1: string}
     */
    public static function headingPrefix(string $line): array
    {
        if (preg_match('/^(#{1,6})\s+(.*)$/', $line, $m) === 1) {
            return [strlen($m[1]), $m[2]];
        }

        return [0, $line];
    }
}
