<?php

declare(strict_types=1);

use DarkSlide\Agent;
use DarkSlide\Archive\TagLimit;
use DarkSlide\Exceptions\ArchiveRefused;
use DarkSlide\Reader\PptxReader;

/*
 * How many attributes one XML element of a file may have, and how much work its namespaces
 * may be. The cases are in
 * tests/fixtures/attribute-limit-cases.json, one file for the PHP, Node and Python
 * engines of Last Word and Dark Slide.
 */

function alFixture(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/../fixtures/attribute-limit-cases.json'), true, 512, JSON_THROW_ON_ERROR);
}

function alPart(array $case, int $count): string
{
    $attributes = implode('', array_map(static fn (int $i): string => str_replace('#', (string) $i, $case['attribute']), range(1, $count)));
    $xml = $case['before'] . str_repeat($case['open'] . $attributes . $case['close'], $case['elements']) . $case['after'];

    return match ($case['encoding']) {
        'utf-8' => $xml,
        'latin-1' => mb_convert_encoding($xml, 'ISO-8859-1', 'UTF-8'),
        'utf-16le' => "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8'),
        'utf-16be' => "\xFE\xFF" . mb_convert_encoding($xml, 'UTF-16BE', 'UTF-8'),
    };
}

/** The file with `$count` attributes on the first element of one part, its own included. */
function alWiden(string $bytes, string $part, int $count): string
{
    $xml = alEntry($bytes, $part);
    expect(preg_match('/<[A-Za-z][^>]*?(?=\/?>)/', $xml, $tag, PREG_OFFSET_CAPTURE))->toBe(1, $part);
    $more = '';
    for ($i = substr_count($tag[0][0], '='); $i < $count; $i++) {
        $more .= " more{$i}=\"1\"";
    }

    return alReplace($bytes, $part, substr_replace($xml, $more, $tag[0][1] + strlen($tag[0][0]), 0));
}

function alEntry(string $bytes, string $part, ?string $xml = null): string
{
    $path = (string) tempnam(sys_get_temp_dir(), 'attributes-');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive();
    $zip->open($path);
    $found = (string) $zip->getFromName($part);
    if ($xml !== null) {
        $zip->addFromString($part, $xml);
    }
    $zip->close();
    $bytes = (string) file_get_contents($path);
    @unlink($path);

    return $xml === null ? $found : $bytes;
}

/** The file with other bytes for one part. */
function alReplace(string $bytes, string $part, string $xml): string
{
    return alEntry($bytes, $part, $xml);
}

/** @return array{?string, ?string, ?int, ?int} reason, limit, max, actual */
function alAnswer(callable $do): array
{
    try {
        $do();
    } catch (ArchiveRefused $e) {
        return [$e->reason, $e->limit, $e->max, $e->actual];
    }

    return [null, null, null, null];
}

const AL_OVER = ['archive_limit', 'maxAttributes', 256, 257];

it('counts the attributes of one element as they are written', function (array $case): void {
    $answers = ['ok' => [null, null, null, null], 'limit' => AL_OVER, 'encoding' => ['archive_unsupported', null, null, null]];

    expect(alAnswer(static fn () => TagLimit::check(alPart($case, 256), 256, PHP_INT_MAX)))->toBe($answers[$case['at256']])
        ->and(alAnswer(static fn () => TagLimit::check(alPart($case, 257), 256, PHP_INT_MAX)))->toBe($answers[$case['at257']]);
    if ($case['at257'] === 'limit') {
        expect(alAnswer(static fn () => TagLimit::check(alPart($case, 257), 257, PHP_INT_MAX)))->toBe($answers['ok']);
    }
})->with(fn () => array_column(array_map(static fn (array $c): array => [$c['name'], [$c]], alFixture()['cases']), 1, 0));

it('says which limit, its value and what the file needs', function (): void {
    expect(static fn () => TagLimit::check('<a' . str_repeat(' a="1"', 1500) . '/>', 1000, PHP_INT_MAX))
        ->toThrow(ArchiveRefused::class, 'Source archive refused: archive_limit (maxAttributes is 1,000; this file needs at least 1,500)');
});

it('checks a long part in the time its length takes', function (string $part): void {
    $start = hrtime(true);
    alAnswer(static fn () => TagLimit::check($part, 256, PHP_INT_MAX));
    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(3.0);
})->with([
    'attributes' => [fn () => '<a' . str_repeat(' a="1"', 1000000) . '/>'],
    'tags in a comment' => [fn () => '<r><!--' . str_repeat('<a' . str_repeat(' a="1"', 300) . '/>', 3000) . '--></r>'],
    'tags in CDATA sections' => [fn () => '<r>' . str_repeat('<![CDATA[<a' . str_repeat(' a="1"', 300) . '/>]]>', 3000) . '</r>'],
    'blanks' => [fn () => '<a' . str_repeat(' ', 5000000) . '/>'],
    'a name' => [fn () => '<a ' . str_repeat('a', 5000000) . '/>'],
    'an open quote' => [fn () => '<a' . str_repeat(' a="1"', 200) . ' a="' . str_repeat(' ', 5000000)],
    'signs' => [fn () => str_repeat('<', 5000000)],
    'elements that declare' => [fn () => '<r>' . str_repeat('<a xmlns="u"><b xmlns:p="u"/></a>', 150000) . '</r>'],
    'elements in elements that declare' => [fn () => '<r xmlns="u">' . str_repeat(str_repeat('<a xmlns:p="u">', 200) . str_repeat('</a>', 200), 1500) . '</r>'],
    'elements that never end' => [fn () => str_repeat('<a xmlns="u">', 400000)],
    'a declaration in a very long element' => [fn () => '<r>' . str_repeat('<a xmlns="u">' . str_repeat('<b>x = y</b>', 90000) . '</a>', 4) . '</r>'],
    'comments that never end' => [fn () => '<r xmlns="u">' . str_repeat('<b/><!-- x', 400000)],
    'declarations without names' => [fn () => '<r>' . str_repeat(' xmlns="u"', 200000) . str_repeat('<', 400000)],
    'UTF-16' => [fn () => "\xFF\xFE<\0a\0" . str_repeat(" \0a\0=\0\"\0\x22\x6F\"\0", 400000) . "/\0>\0"],
]);

function alFile(string $kind = 'pptx'): string
{
    return (string) file_get_contents(__DIR__ . '/../fixtures/foreign-libreoffice.pptx');
}

it('holds every part it reads to the limit, and reads past it when told', function (string $part): void {
    $past = alWiden(alFile(), $part, 257);
    $raised = ['limits' => ['maxAttributes' => 257]];

    expect((new PptxReader())->fromBytes(alWiden(alFile(), $part, 256)))->toBe((new PptxReader())->fromBytes(alFile()))
        ->and(alAnswer(static fn () => (new PptxReader())->fromBytes($past)))->toBe(AL_OVER)
        ->and((new PptxReader())->fromBytes($past, $raised))->toBe((new PptxReader())->fromBytes(alFile()));
})->with(fn () => array_map(static fn (string $part): array => [$part], alFixture()['parts']['pptx']));

it('refuses a wide element in the time its length takes', function (string $part): void {
    $bytes = alWiden(alFile(), $part, 200000);
    $start = hrtime(true);

    expect(alAnswer(static fn () => (new PptxReader())->fromBytes($bytes))[1])->toBe('maxAttributes')
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(3.0);
})->with(['ppt/slides/slide1.xml', 'ppt/slides/_rels/slide1.xml.rels']);

it('holds a conversion to the limit, and converts past it when told', function (): void {
    $past = alWiden(alFile(), '[Content_Types].xml', 257);

    expect(alAnswer(static fn () => Agent::convertTemplate($past)))->toBe(AL_OVER)
        ->and(alAnswer(static fn () => Agent::convertTemplate($past, null, ['limits' => ['maxAttributes' => 257]])))->toBe([null, null, null, null]);
});

/** @param array<string, int> $limits */
function alRead(string $bytes, array $limits = []): array
{
    return (new PptxReader())->fromBytes($bytes, ['limits' => $limits]);
}

/** @param list<array{string, int}> $pieces */
function alPieces(array $pieces, string $encoding = 'utf-8'): string
{
    $xml = '';
    foreach ($pieces as [$text, $times]) {
        $xml .= str_contains($text, '#')
            ? implode('', array_map(static fn (int $i): string => str_replace('#', (string) $i, $text), range(1, $times)))
            : str_repeat($text, $times);
    }

    return $encoding === 'utf-8' ? $xml : "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
}

it('adds up the namespace declarations in scope', function (array $case): void {
    $part = alPieces($case['pieces'], $case['encoding']);
    $lookups = $case['lookups'];

    expect(TagLimit::check($part, 256, $lookups))->toBe($lookups)
        ->and(TagLimit::check($part, 256, $lookups + 5, 5))->toBe($lookups + 5)
        ->and(alAnswer(static fn () => TagLimit::check($part, 256, $lookups - 1)))->toBe(['archive_limit', 'maxNamespaceLookups', $lookups - 1, $lookups]);
})->with(fn () => array_column(array_map(static fn (array $c): array => [$c['name'], [$c]], alFixture()['namespaces']), 1, 0));

it('adds them up the same when a pattern may do little work', function (): void {
    $before = ini_set('pcre.backtrack_limit', '3000');
    try {
        foreach (alFixture()['namespaces'] as $case) {
            expect(TagLimit::check(alPieces($case['pieces'], $case['encoding']), 256, PHP_INT_MAX))->toBe($case['lookups'], $case['name']);
        }
    } finally {
        ini_set('pcre.backtrack_limit', (string) $before);
    }
});

it('refuses a part that would keep the parser busy, in the time its length takes', function (string $kind, string $part): void {
    $bytes = alReplace(alFile($kind), $part, alPieces(alFixture()['hostile']['pieces']));
    $start = hrtime(true);

    expect(array_slice(alAnswer(static fn () => alRead($bytes)), 0, 3))->toBe(['archive_limit', 'maxNamespaceLookups', 250_000_000])
        ->and((hrtime(true) - $start) / 1e9)->toBeLessThan(3.0);
})->with([['pptx', 'ppt/slides/slide1.xml'], ['pptx', 'ppt/slides/_rels/slide1.xml.rels']]);

it('counts all the parts of a file together, and reads one past the limit when told', function (string $kind): void {
    $bytes = alFile($kind);
    $all = alFixture()['lookups'][$kind];

    expect(alRead($bytes, ['maxNamespaceLookups' => $all]))->toBe(alRead($bytes))
        ->and(alAnswer(static fn () => alRead($bytes, ['maxNamespaceLookups' => $all - 1])))->toBe(['archive_limit', 'maxNamespaceLookups', $all - 1, $all]);
})->with(['pptx']);

/** A deck whose slides all name the first one's notes, with a part of 12,120,000 lookups in the place of `$part`. */
function alShared(int $slides, string $part): string
{
    $bytes = Agent::toBytes(['id' => 'd', 'title' => 'T', 'theme' => ['name' => 'default'], 'slides' => array_map(static fn (int $i): array => ['id' => "s{$i}", 'layout' => 'blank', 'notes' => 'N', 'elements' => []], range(1, $slides))]);
    for ($i = 2; $i <= $slides; $i++) {
        $rels = "ppt/slides/_rels/slide{$i}.xml.rels";
        $bytes = alReplace($bytes, $rels, str_replace("notesSlide{$i}.xml", 'notesSlide1.xml', alEntry($bytes, $rels)));
    }

    return alReplace($bytes, $part, alPieces([['<r', 1], [' xmlns:n#="u"', 200], ['>', 1], ['<a/>', 60_400], ['</r>', 1]]));
}

it('counts a part once when it is parsed once, and each time when it is parsed for each slide', function (): void {
    $limits = ['maxNamespaceLookups' => 30_000_000];

    expect(alRead(alShared(4, 'ppt/slideLayouts/slideLayout1.xml'), $limits)['slides'])->toHaveCount(4)
        ->and(alRead(alShared(4, 'ppt/slideMasters/slideMaster1.xml'), $limits)['slides'])->toHaveCount(4)
        ->and(alRead(alShared(2, 'ppt/notesSlides/notesSlide1.xml'), $limits)['slides'])->toHaveCount(2)
        ->and(array_slice(alAnswer(static fn () => alRead(alShared(4, 'ppt/notesSlides/notesSlide1.xml'), $limits)), 0, 3))->toBe(['archive_limit', 'maxNamespaceLookups', 30_000_000]);
});

/** Seconds this takes, the best of two. */
function alSeconds(callable $do): float
{
    $times = [];
    for ($i = 0; $i < 2; $i++) {
        $start = hrtime(true);
        $do();
        $times[] = (hrtime(true) - $start) / 1e9;
    }

    return min($times);
}

it('parses a layout and a master once however many slides name them', function (string $part): void {
    $few = alShared(1, $part);
    $many = alShared(40, $part);

    expect(alSeconds(static fn () => alRead($many)))->toBeLessThan(5 * alSeconds(static fn () => alRead($few)) + 0.5);
})->with(['ppt/slideLayouts/slideLayout1.xml', 'ppt/slideMasters/slideMaster1.xml']);
