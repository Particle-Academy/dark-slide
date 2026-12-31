<?php

declare(strict_types=1);

use DarkSlide\Agent;
use DarkSlide\Archive\TagLimit;
use DarkSlide\Exceptions\ArchiveRefused;
use DarkSlide\Reader\PptxReader;

/*
 * How many attributes one XML element of a file may have. The cases are in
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
    $path = (string) tempnam(sys_get_temp_dir(), 'attributes-');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive();
    $zip->open($path);
    $xml = (string) $zip->getFromName($part);
    expect(preg_match('/<[A-Za-z][^>]*?(?=\/?>)/', $xml, $tag, PREG_OFFSET_CAPTURE))->toBe(1, $part);
    $more = '';
    for ($i = substr_count($tag[0][0], '='); $i < $count; $i++) {
        $more .= " more{$i}=\"1\"";
    }
    $zip->addFromString($part, substr_replace($xml, $more, $tag[0][1] + strlen($tag[0][0]), 0));
    $zip->close();
    $bytes = (string) file_get_contents($path);
    @unlink($path);

    return $bytes;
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

    expect(alAnswer(static fn () => TagLimit::check(alPart($case, 256), 256)))->toBe($answers[$case['at256']])
        ->and(alAnswer(static fn () => TagLimit::check(alPart($case, 257), 256)))->toBe($answers[$case['at257']]);
    if ($case['at257'] === 'limit') {
        expect(alAnswer(static fn () => TagLimit::check(alPart($case, 257), 257)))->toBe($answers['ok']);
    }
})->with(fn () => array_column(array_map(static fn (array $c): array => [$c['name'], [$c]], alFixture()['cases']), 1, 0));

it('says which limit, its value and what the file needs', function (): void {
    expect(static fn () => TagLimit::check('<a' . str_repeat(' a="1"', 1500) . '/>', 1000))
        ->toThrow(ArchiveRefused::class, 'Source archive refused: archive_limit (maxAttributes is 1,000; this file needs at least 1,500)');
});

it('checks a long part in the time its length takes', function (string $part): void {
    $start = hrtime(true);
    alAnswer(static fn () => TagLimit::check($part, 256));
    expect((hrtime(true) - $start) / 1e9)->toBeLessThan(3.0);
})->with([
    'attributes' => [fn () => '<a' . str_repeat(' a="1"', 1000000) . '/>'],
    'tags in a comment' => [fn () => '<r><!--' . str_repeat('<a' . str_repeat(' a="1"', 300) . '/>', 3000) . '--></r>'],
    'tags in CDATA sections' => [fn () => '<r>' . str_repeat('<![CDATA[<a' . str_repeat(' a="1"', 300) . '/>]]>', 3000) . '</r>'],
    'blanks' => [fn () => '<a' . str_repeat(' ', 5000000) . '/>'],
    'a name' => [fn () => '<a ' . str_repeat('a', 5000000) . '/>'],
    'an open quote' => [fn () => '<a' . str_repeat(' a="1"', 200) . ' a="' . str_repeat(' ', 5000000)],
    'signs' => [fn () => str_repeat('<', 5000000)],
    'UTF-16' => [fn () => "\xFF\xFE<\0a\0" . str_repeat(" \0a\0=\0\"\0\x22\x6F\"\0", 400000) . "/\0>\0"],
]);

function alFile(): string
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
