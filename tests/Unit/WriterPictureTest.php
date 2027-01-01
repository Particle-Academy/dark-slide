<?php

declare(strict_types=1);

use DarkSlide\Reader\PptxReader;
use DarkSlide\Writer\PptxWriter;

function sharedWriterFixture(): array
{
    return json_decode(file_get_contents(__DIR__ . '/../fixtures/writer-share.json'), true, 512, JSON_THROW_ON_ERROR);
}

function sharedWriterParts(string $bytes): array
{
    $path = tempnam(sys_get_temp_dir(), 'pictures');
    file_put_contents($path, $bytes);
    $zip = new ZipArchive;
    $zip->open($path);
    $parts = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        $parts[$name] = $zip->getFromIndex($i);
    }
    $zip->close();
    unlink($path);

    return $parts;
}

foreach (sharedWriterFixture()['cases'] as $case) {
    it('stores pictures once with stable first-use names: ' . $case['name'], function () use ($case): void {
        $fixture = sharedWriterFixture();
        $bytes = (new PptxWriter)->toBytes($case['deck']);
        $parts = sharedWriterParts($bytes);
        expect(array_values(array_filter(array_keys($parts), static fn ($n) => str_starts_with($n, 'ppt/media/'))))->toBe($case['parts']);
        $read = (new PptxReader)->fromBytes($bytes);
        unset($read['id']);
        expect($read)->toEqual($fixture['baseline']['php']['reads'][$case['name']]);
        foreach ($parts as $name => $part) {
            if (!preg_match('#^ppt/slides/_rels/slide\d+\.xml\.rels$#', $name)) continue;
            preg_match_all('/Id="(rIdImage\d+)"[^>]*Target="(\.\.\/media\/[^\"]+)"/', $part, $matches);
            expect(count(array_unique($matches[1])))->toBe(count($matches[1]));
            foreach ($matches[2] as $target) expect($parts)->toHaveKey('ppt/' . substr($target, 3));
        }
        if ($case['name'] === 'noRepeat') expect(array_map(static fn ($v) => hash('sha256', $v), $parts))->toBe($fixture['baseline']['php']['parts']);
    });
}

it('resets picture staging on every write', function (): void {
    $fixture = sharedWriterFixture();
    $writer = new PptxWriter;
    foreach ([$fixture['cases'][0], $fixture['cases'][1], $fixture['cases'][0]] as $case) {
        expect($writer->toBytes($case['deck']))->toBe((new PptxWriter)->toBytes($case['deck']));
    }
});

foreach (['once', 'collision', 'resolver', 'charts'] as $mode) {
    it('keeps picture staging exact and avoids repeated inline work: ' . $mode, function () use ($mode): void {
        $process = new Symfony\Component\Process\Process([PHP_BINARY, __DIR__ . '/../Support/WriterPictureProbe.php', $mode]);
        $process->mustRun();
        expect(json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)['ok'])->toBeTrue();
    });
}
