<?php

declare(strict_types=1);

use DarkSlide\Agent;
use DarkSlide\Schema\Schema;

/**
 * Which side each `direction` comes from, for a slide transition and for the two
 * entrances that have one: what the file holds, and what it reads back as. One
 * table, `tests/fixtures/direction-cases.json`, for the PHP, Node and Python engines.
 */
dataset('directions', function () {
    $cases = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/direction-cases.json'), true, 512, JSON_THROW_ON_ERROR)['cases'];
    foreach ($cases as $case) {
        yield $case['effect'] . ' ' . ($case['direction'] ?? 'unstated') . ', from the ' . $case['from'] => [$case];
    }
});

it('comes from the side its direction names', function (array $case) {
    $way = $case['direction'] === null ? [] : ['direction' => $case['direction']];
    $slide = ['id' => 's', 'elements' => []];
    if ($case['effect'] === 'slide') {
        $slide['transition'] = ['kind' => 'slide'] + $way;
    } else {
        $slide['elements'][] = ['id' => 'e', 'type' => 'shape', 'shape' => 'rect', 'x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.2, 'animation' => ['effect' => $case['effect']] + $way];
    }
    $path = (string) tempnam(sys_get_temp_dir(), 'ds-direction-');
    Agent::write(['id' => 'd', 'title' => 'D', 'theme' => ['name' => 'default'], 'slides' => [$slide]], $path);
    $zip = new ZipArchive();
    $zip->open($path);
    $xml = (string) $zip->getFromName('ppt/slides/slide1.xml');
    $zip->close();
    $read = Agent::read($path)['slides'][0];
    @unlink($path);

    expect($xml)->toContain($case['file'])
        ->and(($case['effect'] === 'slide' ? $read['transition'] : $read['elements'][0]['animation'])['direction'])->toBe($case['read'] ?? $case['direction']);
})->with('directions');

it('says in the schema what each direction means', function () {
    $schema = json_encode(Schema::jsonSchema(), JSON_THROW_ON_ERROR);

    expect(substr_count($schema, Schema::DIRECTIONS_MEAN))->toBe(2);
});
