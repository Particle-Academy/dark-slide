<?php

declare(strict_types=1);

namespace DarkSlide\Reader;

use DarkSlide\Helpers\DesignUnits;
use DarkSlide\Helpers\Emu;
use DarkSlide\Helpers\MarkdownInline;
use SimpleXMLElement;

/**
 * A text body as the deck writes one: `content`, `format` and the `style` the
 * words share.
 *
 * What every run or every paragraph has in common is style; what only some have
 * is markdown, where markdown has a way to say it, and is left out where it has
 * not. (A future list of what a read left out would be filled here: spacing that
 * differs between paragraphs or is stated in another unit, list markers that
 * differ or come from a symbol font, a slant that starts inside a word.)
 *
 * @phpstan-type Run array{text: string, b: bool, i: bool, u: bool, code: bool, sz: ?int, color: ?string, font: ?string, face: string, spc: ?int, cap: string}
 * @phpstan-type Paragraph array{list: ?string, marker: ?string, line: ?int, before: ?int, after: ?int, algn: string, runs: list<Run>}
 */
final class TextBody
{
    /** The colour the writer gives an inline code span. */
    private const CODE_COLOR = '#8B5CF6';

    /** What `# `, `## ` and `### ` multiply the body size by; deeper ones only embolden. */
    private const HEADINGS = [1 => 1.8, 2 => 1.45, 3 => 1.2];

    /** @param string $monoTypeface the mono face the deck records, or '' */
    public function __construct(private readonly string $monoTypeface) {}

    /**
     * The body's words and their style, or null when there is no body.
     * `empty` says that it holds no words.
     *
     * @return array{content: string, format: string, style: array<string, mixed>, empty: bool}|null
     */
    public function read(?SimpleXMLElement $body): ?array
    {
        if ($body === null) {
            return null;
        }
        $paragraphs = [];
        foreach ($body->children(Drawing::NS_A) as $child) {
            if ($child->getName() === 'p') {
                array_push($paragraphs, ...$this->lines($child));
            }
        }

        // A box set in a mono face throughout is a box with that typeface, not a
        // box of code spans, which the writer sets in the deck's own mono face and
        // colours. Nor is a run that holds nothing, or the character that ends a span.
        $words = self::words($paragraphs);
        $face = $words[0]['face'] ?? '';
        $code = $face === $this->monoTypeface ? self::CODE_COLOR : null;
        $throughout = ($words[0]['code'] ?? false) && self::all($words, static fn (array $r): bool => $r['face'] === $face && ($code === null || $r['color'] !== $code));
        foreach ($paragraphs as $p => $paragraph) {
            foreach ($paragraph['runs'] as $r => $run) {
                if ($run['code'] && ($throughout || $run['text'] === '' || str_contains($run['text'], '`'))) {
                    $paragraphs[$p]['runs'][$r]['code'] = false;
                    $paragraphs[$p]['runs'][$r]['font'] = $run['face'];
                }
            }
        }

        $marker = self::listMarker($paragraphs);
        [$headings, $base] = self::headings($paragraphs);
        // Bold and italic shared by EVERY run are the element's style, so they
        // carry no markers. Decided over the element rather than per paragraph: a
        // bold paragraph inside an otherwise plain box used to lose its weight.
        // A heading is bold because it is a heading, so it has no say in it.
        $plain = self::words(array_diff_key($paragraphs, $headings));
        $words = self::words($paragraphs);
        $bold = $plain !== [] && self::all($plain, static fn (array $r): bool => $r['b']);
        $italic = $words !== [] && self::all($words, static fn (array $r): bool => $r['i']);

        $raw = [];
        $marked = [];
        $markdown = false;
        foreach ($paragraphs as $i => $paragraph) {
            $prefix = isset($headings[$i]) ? str_repeat('#', $headings[$i]) . ' ' : ($paragraph['list'] !== null ? '- ' : '');
            [$line, $decorated] = self::line($paragraph['runs'], $prefix, $bold || isset($headings[$i]), $italic);
            $marked[] = $line;
            $raw[] = implode('', array_column($paragraph['runs'], 'text'));
            $markdown = $markdown || $decorated;
        }
        $lines = $markdown ? $marked : $raw;

        return [
            'content' => implode("\n", $lines),
            'format' => $markdown ? 'markdown' : 'plain',
            'style' => self::style($body, $paragraphs, $plain, $base, $marker),
            'empty' => implode('', $lines) === '',
        ];
    }

    /**
     * @param  array<int, Paragraph>  $paragraphs
     * @return list<Run> the runs that hold any text
     */
    private static function words(array $paragraphs): array
    {
        return array_values(array_filter(array_merge([], ...array_column($paragraphs, 'runs')), static fn (array $r): bool => $r['text'] !== ''));
    }

    /** @param list<array<string, mixed>> $items */
    private static function all(array $items, callable $test): bool
    {
        foreach ($items as $item) {
            if (! $test($item)) {
                return false;
            }
        }

        return true;
    }

    /** The value every item has under $key, or null when they differ or there are none. */
    private static function shared(array $items, string $key): int|string|null
    {
        $first = $items[0][$key] ?? null;

        return self::all($items, static fn (array $item): bool => $item[$key] === $first) ? $first : null;
    }

    /**
     * A paragraph's lines, each as a paragraph: a deck has no other way to say
     * that a line ends. Only the first carries the list marker. A field is the
     * text it shows.
     *
     * @return non-empty-list<Paragraph>
     */
    private function lines(SimpleXMLElement $p): array
    {
        $pPr = Drawing::child($p, 'pPr');
        $lines = [[]];
        $n = 0;
        $end = null;
        foreach ($p->children(Drawing::NS_A) as $child) {
            if (in_array($child->getName(), ['r', 'fld'], true)) {
                $lines[$n][] = $this->run(Drawing::child($child, 'rPr'), (string) (Drawing::child($child, 't') ?? ''));
            } elseif ($child->getName() === 'br') {
                // Without words, how they would look is all there is to read.
                if ($lines[$n] === []) {
                    $lines[$n][] = $this->run(Drawing::child($child, 'rPr'), '');
                }
                $lines[++$n] = [];
            } elseif ($child->getName() === 'endParaRPr') {
                $end = $child;
            }
        }
        if ($lines[$n] === [] && $end !== null) {
            $lines[$n][] = $this->run($end, '');
        }

        // A list by its character, by numbers, or (as the writer says it) with no
        // marker. `marker` is null for a character we could not repeat.
        $list = null;
        $marker = null;
        $char = Drawing::child($pPr, 'buChar');
        $auto = Drawing::child($pPr, 'buAutoNum');
        if ($char !== null) {
            $list = 'char';
            $value = Drawing::attr($char, 'char');
            $face = Drawing::attr(Drawing::child($pPr, 'buFont'), 'typeface');
            $marker = in_array($face, ['', 'Arial'], true) && ! in_array($value, ['', 'none', 'number'], true) ? $value : null;
        } elseif ($auto !== null && Drawing::attr($auto, 'type') === 'arabicPeriod' && in_array(Drawing::attr($auto, 'startAt'), ['', '1'], true)) {
            $list = $marker = 'number';
        } elseif (Drawing::child($pPr, 'buNone') !== null && Drawing::attr($pPr, 'indent') === '-228600' && Drawing::attr($pPr, 'marL') === '228600') {
            $list = $marker = 'none';
        }

        $look = [
            'list' => $list,
            'marker' => $marker,
            'line' => Drawing::number(Drawing::child(Drawing::child($pPr, 'lnSpc'), 'spcPct'), 'val'),
            'before' => Drawing::number(Drawing::child(Drawing::child($pPr, 'spcBef'), 'spcPts'), 'val'),
            'after' => Drawing::number(Drawing::child(Drawing::child($pPr, 'spcAft'), 'spcPts'), 'val'),
            'algn' => Drawing::attr($pPr, 'algn'),
        ];

        return array_map(
            static fn (int $i, array $runs): array => ($i > 0 ? ['list' => null, 'marker' => null] : []) + $look + ['runs' => $runs],
            array_keys($lines),
            $lines,
        );
    }

    /** @return Run */
    private function run(?SimpleXMLElement $rPr, string $text): array
    {
        $face = Drawing::attr(Drawing::child($rPr, 'latin'), 'typeface');
        $code = $this->isMono($face);

        return [
            'text' => $text,
            'b' => Drawing::attr($rPr, 'b') === '1',
            'i' => Drawing::attr($rPr, 'i') === '1',
            'u' => ! in_array(Drawing::attr($rPr, 'u'), ['', 'none'], true),
            'code' => $code,
            'sz' => Drawing::number($rPr, 'sz'),
            'color' => Drawing::color(Drawing::child($rPr, 'solidFill')),
            'font' => $code || $face === '' ? null : $face,
            'face' => $face,
            'spc' => Drawing::number($rPr, 'spc', true),
            'cap' => Drawing::attr($rPr, 'cap'),
        ];
    }

    /**
     * Whether a typeface is a mono one: the face the deck RECORDED, then the
     * name. The name alone was enough while the writer always wrote Consolas;
     * "Fira Code" has none of these words in it. The name stays because it is
     * the only thing to go by in a file from anywhere else.
     */
    private function isMono(string $face): bool
    {
        $name = strtolower($face);

        return $name !== '' && ($name === strtolower($this->monoTypeface)
            || str_contains($name, 'consola') || str_contains($name, 'mono') || str_contains($name, 'courier'));
    }

    /**
     * The one marker the box's lists use, as `style.bullet` has it; null for the
     * round one, and for markers that differ or cannot be repeated. In a box
     * that mixes them only the lines with a character stay a list.
     *
     * @param  list<Paragraph>  $paragraphs
     */
    private static function listMarker(array &$paragraphs): ?string
    {
        $marker = self::shared(array_values(array_filter($paragraphs, static fn (array $p): bool => $p['list'] !== null)), 'marker');
        if ($marker !== null) {
            return $marker === '•' ? null : $marker;
        }
        foreach ($paragraphs as $i => $paragraph) {
            if ($paragraph['list'] !== 'char') {
                $paragraphs[$i]['list'] = null;
            }
        }

        return null;
    }

    /**
     * Which paragraphs are headings, and the size of the text they stand over:
     * those that are bold throughout and exactly as much larger as the writer
     * makes a heading. Only when that accounts for the size of every paragraph.
     *
     * @param  list<Paragraph>  $paragraphs
     * @return array{0: array<int, int>, 1: int|float|null} paragraph index => level, and the size
     */
    private static function headings(array $paragraphs): array
    {
        $sizes = [];
        $bold = [];
        foreach ($paragraphs as $i => $paragraph) {
            $words = self::words([$paragraph]);
            if ($words === []) {
                continue;
            }
            $size = self::shared($words, 'sz');
            if ($size === null) {
                return [[], null];
            }
            $sizes[$i] = $size;
            $bold[$i] = $paragraph['list'] === null && self::all($words, static fn (array $r): bool => $r['b']);
        }
        $smallest = $sizes === [] ? 0 : min($sizes);
        if ($smallest === 0 || max($sizes) === $smallest) {
            return [[], null];
        }

        // The smallest is the text. Or the box holds nothing but headings, and
        // the text is the whole number of pixels they are multiples of.
        $bases = [Pixels::fromHundredths($smallest)];
        foreach (self::HEADINGS as $multiplier) {
            $bases[] = (int) floor($smallest / $multiplier / 37.5 + 0.5);
        }
        foreach ($bases as $n => $base) {
            $pt = DesignUnits::fontPt((float) $base, []);
            $levels = [];
            foreach (self::HEADINGS as $level => $multiplier) {
                $levels[Emu::hundredthsOfPoint($pt * $multiplier)] = $level;
            }
            $found = [];
            foreach ($sizes as $i => $size) {
                if ($n === 0 && $size === $smallest) {
                    continue;
                }
                if (! $bold[$i] || ! isset($levels[$size])) {
                    continue 2;
                }
                $found[$i] = $levels[$size];
            }

            return [$found, $base];
        }

        return [[], null];
    }

    /**
     * One paragraph as a line of markdown, and whether it says anything plain
     * text would not.
     *
     * @param  list<Run>  $runs
     * @param  string  $prefix  the heading or list marker
     * @return array{0: string, 1: bool}
     */
    private static function line(array $runs, string $prefix, bool $allBold, bool $allItalic): array
    {
        $pieces = [];
        foreach ($runs as $run) {
            $b = $run['b'] && ! $allBold;
            $i = $run['i'] && ! $allItalic;
            $pieces[] = ['text' => $run['text'], 'b' => $b, 'i' => $i, 'code' => $run['code']];
        }
        // A marker cannot stand beside a space, so the spaces at either end of a
        // slanted or bold stretch are left outside it. They look the same there.
        foreach (['i', 'b'] as $key) {
            $pieces = self::outside(self::joined($pieces), $key, false);
            $pieces = self::joined(self::outside($pieces, $key, true));
        }
        // The space after `# ` belongs to the marker, however much there is.
        if ($prefix !== '' && $prefix[0] === '#') {
            $pieces[0]['text'] = ltrim($pieces[0]['text'], " \t");
            $pieces = self::joined($pieces);
            if ($pieces === []) {
                return ['', false];
            }
        }

        $line = self::mark($pieces, false);
        $pieces = self::joined($pieces);
        // The writer's own reading of the line decides whether it says what the
        // runs do. Where the words themselves look like markers they are escaped.
        if (self::joined(MarkdownInline::tokenize($line)) !== $pieces) {
            $line = self::mark($pieces, true);
        }
        if ($prefix === '' && (MarkdownInline::headingPrefix($line)[0] > 0 || MarkdownInline::bulletPrefix($line)[0])) {
            $line = '\\' . $line;
        }

        return [$prefix . $line, $prefix !== '' || ! self::all($pieces, static fn (array $r): bool => ! $r['b'] && ! $r['i'] && ! $r['code'])];
    }

    /**
     * The runs with the spaces that start each stretch of $key, `b` or `i` (or
     * end it), taken out of it.
     *
     * @param  list<array{text: string, b: bool, i: bool, code: bool}>  $runs
     * @return list<array{text: string, b: bool, i: bool, code: bool}>
     */
    private static function outside(array $runs, string $key, bool $end): array
    {
        $out = [];
        $within = false;
        foreach ($end ? array_reverse($runs) : $runs as $run) {
            if ($run[$key] && ! $within && ! $run['code']) {
                $core = $end ? rtrim($run['text'], " \t") : ltrim($run['text'], " \t");
                if ($core !== $run['text']) {
                    $spaces = $end ? substr($run['text'], strlen($core)) : substr($run['text'], 0, strlen($run['text']) - strlen($core));
                    $out[] = [...$run, 'text' => $spaces, $key => false];
                    $run['text'] = $core;
                }
                if ($core === '') {
                    continue;
                }
            }
            $within = $run[$key];
            $out[] = $run;
        }

        return $end ? array_reverse($out) : $out;
    }

    /**
     * The runs with neighbours that look the same made one. DrawingML splits
     * text into runs for reasons that have nothing to do with emphasis, and a
     * marker per run would close a span and open it again, which reads as the
     * inverse.
     *
     * @param  list<array{text: string, b: bool, i: bool, code: bool}>  $runs
     * @return list<array{text: string, b: bool, i: bool, code: bool}>
     */
    private static function joined(array $runs): array
    {
        $out = [];
        foreach ($runs as $run) {
            if ($run['text'] === '') {
                continue;
            }
            $last = array_key_last($out);
            if ($last !== null && $out[$last]['b'] === $run['b'] && $out[$last]['i'] === $run['i'] && $out[$last]['code'] === $run['code']) {
                $out[$last]['text'] .= $run['text'];
            } else {
                $out[] = $run;
            }
        }

        return $out;
    }

    /**
     * The runs with their markers. A slant that starts inside a word cannot be
     * marked, so it is dropped, from $runs too.
     *
     * @param  list<array{text: string, b: bool, i: bool, code: bool}>  $runs
     */
    private static function mark(array &$runs, bool $escape): string
    {
        $line = '';
        $b = false;
        $i = false;
        $last = count($runs) - 1;
        foreach ($runs as $n => $run) {
            $word = preg_match('/[A-Za-z0-9_]$/D', $line) === 1;
            if ($word && $run['i'] && ! $i && ! $b && ! $run['b']) {
                $runs[$n]['i'] = $run['i'] = false;
            }
            $between = self::markers($b, $i, $run['b'], $run['i'], $word);
            $text = $run['text'];
            if ($run['code']) {
                $text = '`' . $text . '`';
            } elseif ($escape) {
                $text = self::escaped($text, $n < $last || $run['b'] || $run['i']);
            }
            $line .= $between . $text;
            $b = $run['b'];
            $i = $run['i'];
        }

        return $line . self::markers($b, $i, false, false);
    }

    /**
     * What stands between two runs: the end of one emphasis and the start of the
     * next. A slant cannot start right after a letter, so inside bold text the
     * bold is closed and opened again in front of it.
     */
    private static function markers(bool $b, bool $i, bool $nextB, bool $nextI, bool $word = false): string
    {
        if ($i === $nextI) {
            return $b === $nextB ? '' : ($i ? '**' : ($b ? '**' : '') . ($nextB ? '**' : ''));
        }
        if ($b === $nextB && ! ($b && $nextI && $word)) {
            return '*';
        }

        return ($b ? '**' : '') . ($i ? '*' : '') . ($nextB ? '**' : '') . ($nextI ? '*' : '');
    }

    /** Words with a backslash before every character that would be read as a marker. */
    private static function escaped(string $text, bool $markerFollows): string
    {
        $text = (string) preg_replace('/\\\\(?=[!-\\/:-@\\[-`{-~])|[*_`]/', '\\\\$0', $text);

        return $markerFollows && str_ends_with($text, '\\') ? $text . '\\' : $text;
    }

    /**
     * What the whole body shares.
     *
     * @param  list<Paragraph>  $paragraphs
     * @param  list<Run>  $plain  the runs of the paragraphs that are not headings
     * @return array<string, mixed>
     */
    private static function style(SimpleXMLElement $body, array $paragraphs, array $plain, int|float|null $base, ?string $marker): array
    {
        $words = self::words($paragraphs);
        // An empty box says how its words would look.
        $all = $words !== [] ? $words : array_merge([], ...array_column($paragraphs, 'runs'));
        $body_ = $words !== [] ? $plain : $all;
        $first = null;
        foreach ($body_ !== [] ? $body_ : $all as $run) {
            if (! $run['code']) {
                $first = $run;
                break;
            }
        }

        $style = [];
        $size = $first['sz'] ?? $all[0]['sz'] ?? null;
        if ($base !== null || $size !== null) {
            $style['fontSize'] = $base ?? Pixels::fromHundredths($size);
        }
        if ($body_ !== [] && self::all($body_, static fn (array $r): bool => $r['b'])) {
            $style['weight'] = 700;
        }
        if ($all !== [] && self::all($all, static fn (array $r): bool => $r['i'])) {
            $style['italic'] = true;
        }
        if ($all !== [] && self::all($all, static fn (array $r): bool => $r['u'])) {
            $style['underline'] = true;
        }
        if ($first !== null && $first['color'] !== null) {
            $style['color'] = $first['color'];
        }
        if ($first !== null && $first['font'] !== null) {
            $style['fontFamily'] = $first['font'];
        }

        $align = match ($paragraphs[0]['algn'] ?? '') {
            'ctr' => 'center',
            'r' => 'right',
            'just' => 'justify',
            default => null,
        };
        if ($align !== null) {
            $style['align'] = $align;
        }
        $vertical = match (Drawing::attr(Drawing::child($body, 'bodyPr'), 'anchor')) {
            'ctr' => 'middle',
            'b' => 'bottom',
            default => null,
        };
        if ($vertical !== null) {
            $style['verticalAlign'] = $vertical;
        }

        $line = self::shared($paragraphs, 'line');
        if ($line !== null) {
            $style['lineHeight'] = Pixels::whole($line / 100000);
        }
        foreach (['spaceBefore' => self::shared($paragraphs, 'before'), 'spaceAfter' => self::shared($paragraphs, 'after'), 'letterSpacing' => self::shared($all, 'spc')] as $key => $value) {
            if ($value !== null) {
                $style[$key] = Pixels::fromHundredths($value);
            }
        }
        $caps = self::shared($all, 'cap');
        if ($caps === 'small' || $caps === 'all') {
            $style['caps'] = $caps;
        }
        if ($marker !== null) {
            $style['bullet'] = $marker;
        }

        return $style;
    }
}
