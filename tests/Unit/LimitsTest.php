<?php

declare(strict_types=1);

use DarkSlide\Agent;
use DarkSlide\Exceptions\ArchiveRefused;
use DarkSlide\Limits;

/**
 * The limits an app can set, and the links the writer writes. One table,
 * `tests/fixtures/limits-cases.json`, for the PHP, Node and Python engines. What
 * a limit on a slide's content does is in `read-back-cases.json`.
 */
function limitsTable(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/../fixtures/limits-cases.json'), true, 512, JSON_THROW_ON_ERROR);
}

function linkedDeck(string $href): array
{
    $box = ['x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.2, 'href' => $href];

    return ['id' => 'd', 'title' => 'D', 'theme' => ['name' => 'default'], 'slides' => [['id' => 's', 'elements' => [
        ['id' => 'shape', 'type' => 'shape', 'shape' => 'rect'] + $box,
        ['id' => 'text', 'type' => 'text', 'content' => 'words'] + $box,
    ]]]];
}

/** @return callable(array<string, mixed>): mixed each way in that takes limits, by name */
function limitedCalls(): array
{
    $bytes = (string) base64_decode(limitsTable()['file'], true);
    $path = (string) tempnam(sys_get_temp_dir(), 'ds-limits-');
    file_put_contents($path, $bytes);

    return [
        'read' => static fn (array $o): mixed => Agent::read($path, $o),
        'DarkSlide::read' => static fn (array $o): mixed => (new DarkSlide\DarkSlide())->read($path, $o),
        'fromBytes' => static fn (array $o): mixed => (new DarkSlide\Reader\PptxReader())->fromBytes($bytes, $o),
        'convertTemplate' => static fn (array $o): mixed => Agent::convertTemplate($bytes, 'template', $o),
        'convertTemplate, from a path' => static fn (array $o): mixed => Agent::convertTemplate($path, 'template', $o),
        'toBytes' => static fn (array $o): mixed => Agent::toBytes(linkedDeck('https://example.com/'), $o),
    ];
}

/** @param callable(): mixed $call */
function refusalOf(callable $call): ?string
{
    try {
        $call();
    } catch (ArchiveRefused $e) {
        return $e->reason;
    }

    return null;
}

it('writes a link only when it is one that can be read', function (array $case) {
    $options = isset($case['limits']) ? ['limits' => $case['limits']] : [];
    $path = (string) tempnam(sys_get_temp_dir(), 'ds-limits-');
    Agent::write(linkedDeck($case['href']), $path, $options);
    $zip = new ZipArchive();
    $zip->open($path);
    $xml = (string) $zip->getFromName('ppt/slides/slide1.xml');
    $rels = (string) $zip->getFromName('ppt/slides/_rels/slide1.xml.rels');
    $zip->close();
    $elements = Agent::read($path, $options)['slides'][0]['elements'];
    @unlink($path);

    expect(substr_count($xml, '<a:hlinkClick'))->toBe($case['written'] ? 2 : 0)
        ->and(str_contains($rels, 'hyperlink'))->toBe($case['written'])
        ->and(array_column($elements, 'id'))->toBe(['shape', 'text'])
        ->and($elements[0]['href'] ?? null)->toBe($case['written'] ? $case['href'] : null);
})->with(fn () => array_map(static fn (array $c): array => [$c], limitsTable()['links']));

it('has the defaults it documents', function () {
    expect(Limits::from([]))->toEqual(limitsTable()['defaults'])
        ->and(Limits::from(['limits' => ['maxEntries' => 5]]))->toEqual(['maxEntries' => 5] + limitsTable()['defaults']);
});

it('refuses a file past an archive limit, wherever it comes in', function () {
    foreach (limitedCalls() as $name => $call) {
        foreach ($name === 'toBytes' ? [] : limitsTable()['archive'] as $limit => $value) {
            expect(refusalOf(static fn () => $call(['limits' => [$limit => $value]])))->toBe('archive_limit', "{$name} {$limit}");
        }
        expect(refusalOf(static fn () => $call([])))->toBeNull($name);
    }
});

it('refuses a limit it does not know, or that is not a whole number', function () {
    foreach (limitedCalls() as $name => $call) {
        foreach ([...limitsTable()['refused'], 'none'] as $limits) {
            expect(refusalOf(static fn () => $call(['limits' => $limits])))->toBe('archive_limits', $name . json_encode($limits));
        }
    }
});
