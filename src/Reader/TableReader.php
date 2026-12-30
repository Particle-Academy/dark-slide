<?php

declare(strict_types=1);

namespace DarkSlide\Reader;

use SimpleXMLElement;

/**
 * A table, read as the cell model that writes it (Table\TableResolver): what
 * the body cells share becomes the table's `style`, the header row's look
 * becomes `style.header`, the band on every second body row becomes
 * `style.stripe`, and a cell carries only what it does differently.
 *
 * Text colour and size, and the fill of the band, are always stated. The rest
 * (insets, borders, vertical alignment, row heights, underline, letter spacing,
 * capitals) is stated only where it is not what the writer does by itself, so a
 * plain table stays as short as it was written.
 *
 * @phpstan-type Side array{width: int|float, color: string, style?: string}|false|null  false: no line; null: the file does not say
 * @phpstan-type Sides array{left: Side, right: Side, top: Side, bottom: Side}
 */
final class TableReader
{
    private const SIDES = ['left' => 'lnL', 'right' => 'lnR', 'top' => 'lnT', 'bottom' => 'lnB'];

    /** What the writer draws when nothing is said: 0.75pt. */
    private const DEFAULT_BORDER = ['width' => 2, 'color' => '#D9DEE4'];

    private const INSETS = ['left' => 91440, 'right' => 91440, 'top' => 45720, 'bottom' => 45720];

    /** Row heights the writer uses when nothing is said: 40pt and 30pt. */
    private const HEADER_HEIGHT = 508000;

    private const BODY_HEIGHT = 381000;

    /** Cell properties that are stated only when they differ from these. */
    private const DEFAULTS = ['underline' => false, 'letterSpacing' => 0, 'caps' => 'none', 'anchor' => 'middle'];

    /**
     * @return array{columns: list<array<string, mixed>>, rows: list<array<string, mixed>>, style: array<string, mixed>}|null
     */
    public static function read(SimpleXMLElement $tbl): ?array
    {
        $grid = [];
        $heights = [];
        foreach ($tbl->children(Drawing::NS_A) as $tr) {
            if ($tr->getName() !== 'tr') {
                continue;
            }
            $cells = [];
            foreach ($tr->children(Drawing::NS_A) as $tc) {
                if ($tc->getName() === 'tc') {
                    $cells[] = self::cell($tc);
                }
            }
            $grid[] = $cells;
            $heights[] = Drawing::number($tr, 'h');
        }
        if ($grid === []) {
            return null;
        }

        // Whether row 0 is a header is DECLARED, not assumed. `a:tblPr/@firstRow`
        // is the only thing that says so, and header-less tables are ordinary
        // now — every metadataGrid and kpiBand is one. Assuming a header
        // promoted a row of DATA to column labels and dropped it from the rows,
        // silently losing content on the way back in.
        $hasHeader = Drawing::attr(Drawing::child($tbl, 'tblPr'), 'firstRow') === '1';
        $body = $hasHeader ? array_slice($grid, 1) : $grid;
        $heads = $hasHeader ? $grid[0] : [];

        // Column widths come from the grid, as fractions of the table, so a
        // table written with unequal columns reads back with them.
        $widths = [];
        foreach (Drawing::child($tbl, 'tblGrid')?->children(Drawing::NS_A) ?? [] as $col) {
            if ($col->getName() === 'gridCol') {
                $widths[] = (int) Drawing::attr($col, 'w');
            }
        }
        $total = array_sum($widths);
        $columnCount = max(count($grid[0]), count($widths));

        $cells = array_merge([], ...$body);
        $live = array_values(array_filter($cells, static fn (array $c): bool => ! $c['covered']));
        $color = self::modal(array_column($cells, 'color'));
        $size = self::modal(array_column($cells, 'fontSize'));
        $odd = [];
        foreach ($body as $r => $row) {
            if ($r % 2 === 1) {
                array_push($odd, ...array_column($row, 'fill'));
            }
        }
        $stripe = self::modal($odd);

        $style = ['stripe' => $stripe === null ? false : ['fill' => $stripe]];
        if ($color !== null) {
            $style['color'] = $color;
        }
        if ($size !== null) {
            $style['fontSize'] = $size;
        }

        // What the table says for every cell, the header's included.
        $shared = [];
        foreach (self::DEFAULTS as $key => $default) {
            $shared[$key] = self::modal(array_column($live, $key)) ?? $default;
            if ($shared[$key] !== $default) {
                $style[$key] = $shared[$key];
            }
        }
        $insets = self::modal(array_column($live, 'insets')) ?? self::INSETS;
        if ($insets !== self::INSETS) {
            $style['padding'] = self::insets($insets);
        }
        $default = array_fill_keys(array_keys(self::SIDES), ['outer' => self::DEFAULT_BORDER, 'inner' => self::DEFAULT_BORDER]);
        $lines = self::lines($body, $columnCount, ! $hasHeader, true);
        $spec = $lines === null || self::alike($lines, $default) ? null : self::borders($lines);
        if ($spec !== null) {
            $style['borders'] = $spec;
        } else {
            $lines = $default;
        }
        $height = self::modal(array_slice($heights, $hasHeader ? 1 : 0)) ?? self::BODY_HEIGHT;
        if ($height !== self::BODY_HEIGHT) {
            $style['body'] = ['height' => Pixels::fromEmu($height, 4)];
        }

        if ($heads !== []) {
            // The first cell with words speaks for the row; an empty one has no look.
            $head = $heads[0];
            foreach ($heads as $cell) {
                if ($cell['text'] !== '') {
                    $head = $cell;
                    break;
                }
            }
            $header = ['fill' => $head['fill'] ?? 'none', 'bold' => $head['bold']];
            if ($head['color'] !== null) {
                $header['color'] = $head['color'];
            }
            if ($head['fontSize'] !== null && $head['fontSize'] !== $size) {
                $header['fontSize'] = $head['fontSize'];
            }
            if ($head['italic']) {
                $header['italic'] = true;
            }
            if ($head['fontFamily'] !== null) {
                $header['fontFamily'] = $head['fontFamily'];
            }
            foreach ($shared as $key => $value) {
                if ($head[$key] !== null && $head[$key] !== $value) {
                    $header[$key] = $head[$key];
                }
            }
            if ($head['insets'] !== $insets) {
                $header['padding'] = self::insets($head['insets']) ?? self::everySide($head['insets']);
            }
            $headLines = self::lines([$heads], $columnCount, true, $body === []);
            if ($headLines !== null && ! self::alike($headLines, $lines)) {
                $spec = self::borders($headLines);
                if ($spec !== null) {
                    $header['borders'] = $spec;
                }
            }
            $headHeight = $heights[0];
            if ($headHeight !== null && $headHeight !== self::HEADER_HEIGHT) {
                $header['height'] = Pixels::fromEmu($headHeight, 4);
            }
            $style['header'] = $header;
        } else {
            $style['header'] = false;
        }

        // Only a column can align one header cell and not the next, and its cells
        // then follow it unless they say otherwise.
        $columns = [];
        for ($i = 0; $i < $columnCount; $i++) {
            $column = ['key' => 'col' . ($i + 1), 'label' => $heads[$i]['text'] ?? ''];
            if ($total > 0 && isset($widths[$i])) {
                $column['width'] = $widths[$i] / $total;
            }
            if (isset($heads[$i]) && $heads[$i]['align'] !== null) {
                $column['align'] = $heads[$i]['align'];
            }
            if (isset($heads[$i], $head) && $heads[$i]['anchor'] !== $head['anchor']) {
                $column['anchor'] = $heads[$i]['anchor'];
            }
            $columns[] = $column;
        }

        $rows = [];
        foreach ($body as $r => $row) {
            $band = $r % 2 === 1 ? $stripe : null;
            $data = [];
            foreach ($columns as $i => $column) {
                $cell = $row[$i] ?? null;
                if ($cell === null) {
                    continue;
                }
                if ($cell['covered']) {
                    $data[$column['key']] = '';
                    continue;
                }
                $own = [];
                if ($cell['fill'] !== $band) {
                    // A cell with no fill on a banded row has to say so.
                    $own['fill'] = $cell['fill'] ?? 'none';
                }
                if ($cell['color'] !== null && $cell['color'] !== $color) {
                    $own['color'] = $cell['color'];
                }
                foreach (['bold', 'italic'] as $flag) {
                    if ($cell[$flag]) {
                        $own[$flag] = true;
                    }
                }
                if ($cell['fontSize'] !== null && $cell['fontSize'] !== $size) {
                    $own['fontSize'] = $cell['fontSize'];
                }
                if ($cell['align'] !== null || isset($column['align'])) {
                    $own['align'] = $cell['align'] ?? 'left';
                }
                if ($cell['fontFamily'] !== null) {
                    $own['fontFamily'] = $cell['fontFamily'];
                }
                foreach (['anchor' => $column['anchor'] ?? $shared['anchor']] + $shared as $key => $value) {
                    if ($cell[$key] !== null && $cell[$key] !== $value) {
                        $own[$key] = $cell[$key];
                    }
                }
                if ($cell['insets'] !== $insets) {
                    $own['padding'] = self::insets($cell['insets']) ?? self::everySide($cell['insets']);
                }
                $borders = self::ownBorders($cell['borders'], $lines, [
                    'left' => $i === 0, 'right' => $i === $columnCount - 1,
                    'top' => ! $hasHeader && $r === 0, 'bottom' => $r === count($body) - 1,
                ]);
                if ($borders !== null) {
                    $own['borders'] = $borders;
                }
                // A span reaches no further than the table does.
                foreach (['colSpan' => $columnCount - $i, 'rowSpan' => count($body) - $r] as $key => $room) {
                    if (min($cell[$key], $room) > 1) {
                        $own[$key] = min($cell[$key], $room);
                    }
                }
                $data[$column['key']] = $own === [] ? $cell['text'] : ['text' => $cell['text']] + $own;
            }
            $tall = $heights[$r + ($hasHeader ? 1 : 0)];
            if ($tall !== null && $tall !== $height) {
                $data['height'] = Pixels::fromEmu($tall, 4);
            }
            $rows[] = $data;
        }

        return ['columns' => $columns, 'rows' => $rows, 'style' => $style];
    }

    /**
     * One cell's words and look. A property its words carry is null when there
     * are no words to carry it; a border is null when the file does not state it.
     *
     * @return array<string, mixed>
     */
    private static function cell(SimpleXMLElement $tc): array
    {
        $text = '';
        $rPr = null;
        $end = null;
        $algn = null;
        foreach (Drawing::child($tc, 'txBody')?->children(Drawing::NS_A) ?? [] as $p) {
            if ($p->getName() !== 'p') {
                continue;
            }
            $algn ??= Drawing::attr(Drawing::child($p, 'pPr'), 'algn');
            foreach ($p->children(Drawing::NS_A) as $child) {
                if (in_array($child->getName(), ['r', 'fld'], true)) {
                    $text .= (string) (Drawing::child($child, 't') ?? '');
                }
                if ($child->getName() === 'r') {
                    $rPr ??= Drawing::child($child, 'rPr');
                } elseif ($child->getName() === 'endParaRPr') {
                    $end ??= $child;
                }
            }
        }
        $look = $rPr ?? $end;
        $words = $text !== '';
        $size = Drawing::number($look, 'sz');
        $face = Drawing::attr(Drawing::child($look, 'latin'), 'typeface');
        $caps = Drawing::attr($look, 'cap');

        $tcPr = Drawing::child($tc, 'tcPr');
        $insets = [];
        foreach (['left' => 'marL', 'right' => 'marR', 'top' => 'marT', 'bottom' => 'marB'] as $side => $name) {
            $insets[$side] = Drawing::number($tcPr, $name) ?? self::INSETS[$side];
        }
        $borders = [];
        foreach (self::SIDES as $side => $name) {
            $borders[$side] = self::border(Drawing::child($tcPr, $name));
        }

        return [
            'text' => $text,
            'covered' => in_array(Drawing::attr($tc, 'hMerge'), ['1', 'true'], true) || in_array(Drawing::attr($tc, 'vMerge'), ['1', 'true'], true),
            'colSpan' => Drawing::number($tc, 'gridSpan') ?? 1,
            'rowSpan' => Drawing::number($tc, 'rowSpan') ?? 1,
            'fill' => Drawing::color(Drawing::child($tcPr, 'solidFill')),
            'color' => Drawing::color(Drawing::child($look, 'solidFill')),
            'bold' => Drawing::attr($look, 'b') === '1',
            'italic' => Drawing::attr($look, 'i') === '1',
            'fontSize' => $size === null ? null : Pixels::fromHundredths($size),
            'fontFamily' => $face === '' ? null : $face,
            'align' => match ($algn) {
                'ctr' => 'center',
                'r' => 'right',
                'just' => 'justify',
                default => null,
            },
            'anchor' => match (Drawing::attr($tcPr, 'anchor')) {
                'ctr' => 'middle',
                'b' => 'bottom',
                default => 'top',
            },
            'underline' => $words ? ! in_array(Drawing::attr($look, 'u'), ['', 'none'], true) : null,
            'letterSpacing' => $words ? Pixels::fromHundredths(Drawing::number($look, 'spc', true) ?? 0) : null,
            'caps' => $words ? (in_array($caps, ['small', 'all'], true) ? $caps : 'none') : null,
            'insets' => $insets,
            'borders' => $borders,
        ];
    }

    /** @return Side */
    private static function border(?SimpleXMLElement $line): array|false|null
    {
        if ($line === null) {
            return null;
        }
        if (Drawing::child($line, 'noFill') !== null) {
            return false;
        }
        $color = Drawing::opaque(Drawing::child($line, 'solidFill'));
        $width = Drawing::attr($line, 'w') === '' ? 9525 : Drawing::number($line, 'w');
        if ($color === null || $width === null || $width === 0) {
            return null;
        }
        $dash = Drawing::attr(Drawing::child($line, 'prstDash'), 'val');

        // A table rule is solid, dashed or dotted; any other pattern is drawn solid.
        return ['width' => Pixels::fromEmu($width, 4), 'color' => $color, ...(in_array($dash, ['dash', 'dot'], true) ? ['style' => $dash] : [])];
    }

    /**
     * The rules most cells have, side by side, told apart by whether the side is
     * the table's own edge. Null when no cell states any.
     *
     * @param  list<list<array<string, mixed>>>  $rows
     * @param  bool  $first  whether the first of these rows is the table's first
     * @param  bool  $last  whether the last of these rows is the table's last
     * @return array<string, array{outer: Side, inner: Side}>|null
     */
    private static function lines(array $rows, int $columnCount, bool $first, bool $last): ?array
    {
        $seen = array_fill_keys(array_keys(self::SIDES), ['outer' => [], 'inner' => []]);
        foreach ($rows as $r => $row) {
            foreach ($row as $c => $cell) {
                if ($cell['covered']) {
                    continue;
                }
                $edge = [
                    'left' => $c === 0, 'right' => $c === $columnCount - 1,
                    'top' => $first && $r === 0, 'bottom' => $last && $r === count($rows) - 1,
                ];
                foreach ($cell['borders'] as $side => $line) {
                    $seen[$side][$edge[$side] ? 'outer' : 'inner'][] = $line;
                }
            }
        }
        $out = [];
        $any = false;
        foreach ($seen as $side => $places) {
            foreach ($places as $place => $values) {
                $out[$side][$place] = self::modal($values);
                $any = $any || $out[$side][$place] !== null;
            }
        }

        return $any ? $out : null;
    }

    /** Whether two sets of rules agree wherever the first one says anything. */
    private static function alike(array $lines, array $others): bool
    {
        foreach ($lines as $side => $places) {
            foreach ($places as $place => $line) {
                if ($line !== null && $line !== $others[$side][$place]) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * The rules as a `borders` spec: `outer` and `inner` where the edge of the
     * table differs from the inside, then every side they do not account for.
     * Null when no spec can say it.
     *
     * @param  array<string, array{outer: Side, inner: Side}>  $lines  changed to what the spec really says
     * @return array<string, mixed>|false|null
     */
    private static function borders(array &$lines): array|false|null
    {
        $outer = null;
        $inner = null;
        foreach ($lines as $places) {
            if ($places['outer'] !== null && $places['inner'] !== null && $places['outer'] !== $places['inner']) {
                [$outer, $inner] = [$places['outer'], $places['inner']];
                break;
            }
        }
        $split = $outer !== null;
        $sides = [];
        foreach ($lines as $side => $places) {
            if ($split && ($places['outer'] ?? $outer) === $outer && ($places['inner'] ?? $inner) === $inner) {
                $lines[$side] = ['outer' => $outer, 'inner' => $inner];
                continue;
            }
            if ($places['outer'] !== null && $places['inner'] !== null && $places['outer'] !== $places['inner']) {
                return null;
            }
            $sides[$side] = $places['outer'] ?? $places['inner'] ?? self::DEFAULT_BORDER;
            $lines[$side] = ['outer' => $sides[$side], 'inner' => $sides[$side]];
        }
        if ($split) {
            return ['outer' => $outer, 'inner' => $inner] + $sides;
        }

        return self::compact($sides);
    }

    /** One spec for four sides that agree; the sides themselves otherwise. */
    private static function compact(array $sides): array|false
    {
        $first = $sides['left'] ?? null;
        foreach (array_keys(self::SIDES) as $side) {
            if (($sides[$side] ?? null) !== $first) {
                return $sides;
            }
        }

        return $first ?? $sides;
    }

    /**
     * What a cell says about its rules that the table does not.
     *
     * @param  Sides  $borders
     * @param  array<string, bool>  $edges  whether each side is the table's own edge
     * @return array<string, mixed>|false|null
     */
    private static function ownBorders(array $borders, array $lines, array $edges): array|false|null
    {
        $own = [];
        foreach ($borders as $side => $line) {
            if ($line !== null && $line !== $lines[$side][$edges[$side] ? 'outer' : 'inner']) {
                $own[$side] = $line;
            }
        }
        if ($own === []) {
            return null;
        }

        return count($own) === 4 ? self::compact($own) : $own;
    }

    /** @param array<string, int> $insets */
    private static function insets(array $insets): int|float|array|null
    {
        return TextBox::sides($insets);
    }

    /**
     * @param  array<string, int>  $insets
     * @return array<string, int|float>
     */
    private static function everySide(array $insets): array
    {
        return array_map(static fn (int $emu): int|float => Pixels::fromEmu($emu, 4), $insets);
    }

    /**
     * The most common non-null value; a tie goes to the one seen first, so
     * the three engines pick the same.
     *
     * @param  list<mixed>  $values
     */
    private static function modal(array $values): mixed
    {
        $best = null;
        $bestCount = 0;
        $seen = [];
        foreach ($values as $v) {
            if ($v === null) {
                continue;
            }
            $key = json_encode($v);
            $seen[$key] = ($seen[$key] ?? 0) + 1;
            if ($seen[$key] > $bestCount) {
                $best = $v;
                $bestCount = $seen[$key];
            }
        }

        return $best;
    }
}
