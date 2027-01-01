<?php

declare(strict_types=1);

namespace DarkSlide\Reader {
    function base64_encode(string $value): string
    {
        \PictureCacheProbe::$encodes++;

        return \base64_encode($value);
    }
}

namespace {
    final class PictureCacheProbe
    {
        public static int $encodes = 0;
    }

    require __DIR__ . '/../../vendor/autoload.php';
    $fixture = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/reader-budget.json'), true, 512, JSON_THROW_ON_ERROR)['picture'];
    $reader = new \DarkSlide\Reader\PptxReader();
    $read = static fn (string $data, array $options = []): array => $reader->fromBytes((string) base64_decode($data, true), $options);
    $sources = static fn (array $deck): array => array_map(static fn (array $slide): ?string => $slide['elements'][0]['src'] ?? null, $deck['slides']);
    $expected = 'data:image/png;base64,' . $fixture['image'];
    $ok = false;
    if ($argv[1] === 'same' || $argv[1] === 'limited') {
        $options = $argv[1] === 'limited' ? ['limits' => ['maxExpandedBytes' => $fixture['expanded']]] : [];
        $ok = $sources($read($fixture['data'], $options)) === array_fill(0, $fixture['uses'], $expected);
    } elseif ($argv[1] === 'key') {
        $values = $sources($read($fixture['two']));
        $ok = array_slice($values, 0, 6) === array_fill(0, 6, $expected)
            && $values[6] !== $expected && count(array_unique(array_slice($values, 6))) === 1;
    } elseif ($argv[1] === 'reset') {
        $first = $sources($read($fixture['data']));
        $again = $sources($read($fixture['data']));
        $different = $sources($read($fixture['different']));
        $missing = $sources($read($fixture['missing']));
        $opaque = $sources($read($fixture['opaque']));
        $ok = $first === $again && $different[0] !== $first[0]
            && count(array_unique($different)) === 1
            && $missing === array_fill(0, $fixture['uses'], '')
            && $opaque === array_fill(0, $fixture['uses'], 'data:application/octet-stream;base64,RXhhbXBsZQ==');
    }
    echo json_encode(['ok' => $ok, 'encodes' => PictureCacheProbe::$encodes], JSON_THROW_ON_ERROR), "\n";
}
