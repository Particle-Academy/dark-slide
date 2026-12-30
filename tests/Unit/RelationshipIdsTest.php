<?php

declare(strict_types=1);

use DarkSlide\Agent;
use DarkSlide\Reader\PptxReader;

/**
 * Every relationship id in a part is used once, and an older file where a
 * picture shares an id with the slide's layout or notes still reads whole. One
 * table, `tests/fixtures/relationship-ids.json`, for the PHP, Node and Python engines.
 */
function relationshipIds(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/../fixtures/relationship-ids.json'), true, 512, JSON_THROW_ON_ERROR);
}

it('uses a relationship id once in a part', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'ds-rel-ids-');
    Agent::write(relationshipIds()['deck'], $path);
    $zip = new ZipArchive();
    $zip->open($path);
    $repeated = [];
    $visited = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $part = (string) $zip->getNameIndex($i);
        if (! str_ends_with($part, '.rels')) {
            continue;
        }
        $visited++;
        preg_match_all('/ Id="([^"]+)"/', (string) $zip->getFromIndex($i), $ids);
        if (count(array_unique($ids[1])) !== count($ids[1])) {
            $repeated[$part] = $ids[1];
        }
    }
    $zip->close();
    @unlink($path);

    expect($repeated)->toBe([])->and($visited)->toBeGreaterThan(5);
});

it('reads every picture and note', function (bool $older) {
    $table = relationshipIds();
    $bytes = $older ? (string) base64_decode($table['olderFile'], true) : Agent::toBytes($table['deck']);
    $pictures = [];
    $notes = [];
    foreach ((new PptxReader())->fromBytes($bytes)['slides'] as $i => $slide) {
        $id = 's' . ($i + 1);
        foreach ($slide['elements'] as $element) {
            if ($element['type'] === 'image') {
                $pictures[$id][$element['id']] = $element['src'];
            }
        }
        if (isset($slide['notes'])) {
            $notes[$id] = $slide['notes'];
        }
    }

    expect($pictures)->toBe($table['pictures'])->and($notes)->toBe($table['notes']);
})->with(['of a file written now' => false, 'of an older file' => true]);
