<?php

declare(strict_types=1);

namespace DarkSlide\Writer {
    function base64_decode(string $value, bool $strict = false): string|false
    {
        \WriterPictureProbe::$decodes++;
        return \base64_decode($value, $strict);
    }

    function crc32(string $value): int
    {
        \WriterPictureProbe::$hashes++;
        return $GLOBALS['argv'][1] === 'collision' ? 0 : \crc32($value);
    }
}

namespace {
    final class WriterPictureProbe
    {
        public static int $decodes = 0;
        public static int $hashes = 0;
    }
    require __DIR__ . '/../../vendor/autoload.php';
    $fixture = json_decode(file_get_contents(__DIR__ . '/../fixtures/writer-share.json'), true, 512, JSON_THROW_ON_ERROR);
    $deck = $fixture['cases'][$argv[1] === 'once' ? 0 : 1]['deck'];
    $resolver = $argv[1] === 'resolver' ? new class($fixture) implements \DarkSlide\ImageResolver {
        public int $calls = 0;
        public function __construct(private array $fixture) {}
        public function resolve(string $src): ?string
        {
            return base64_decode(explode(',', $this->fixture['images'][($this->calls++ % 2) === 0 ? 'a' : 'b'])[1]);
        }
    } : null;
    if ($resolver) foreach ($deck['slides'] as &$slide) $slide['elements'][0]['src'] = $fixture['images']['a'];
    unset($slide);
    $charts = $argv[1] === 'charts' ? new class($fixture) implements \DarkSlide\ChartRenderer {
        public int $calls = 0;
        public function __construct(private array $fixture) {}
        public function render(array $option, int $widthPx, int $heightPx): ?string
        {
            $this->calls++;
            return base64_decode(explode(',', $this->fixture['images']['a'])[1]);
        }
    } : null;
    if ($charts) foreach ($deck['slides'] as &$slide) {
        $slide['elements'][0]['type'] = 'chart';
        $slide['elements'][0]['option'] = ['series' => [['type' => 'gauge']]];
        unset($slide['elements'][0]['src']);
    }
    unset($slide);
    $writer = new \DarkSlide\Writer\PptxWriter(images: $resolver, charts: $charts);
    $bytes = $writer->toBytes($deck);
    $path = tempnam(sys_get_temp_dir(), 'picture');
    file_put_contents($path, $bytes);
    $zip = new \ZipArchive;
    $zip->open($path);
    $pictures = [];
    for ($i = 0; $i < $zip->numFiles; $i++) if (str_starts_with($zip->getNameIndex($i), 'ppt/media/')) $pictures[] = $zip->getFromIndex($i);
    $zip->close(); unlink($path);
    $ok = $argv[1] === 'once'
        ? count($pictures) === 1 && WriterPictureProbe::$decodes === 1 && WriterPictureProbe::$hashes === 1
        : count($pictures) === 2 && $pictures[0] !== $pictures[1];
    if ($resolver) $ok = $ok && $resolver->calls === count($deck['slides']);
    if ($charts) $ok = count($pictures) === 1 && $charts->calls === count($deck['slides']);
    echo json_encode(['ok' => $ok, 'decodes' => WriterPictureProbe::$decodes, 'hashes' => WriterPictureProbe::$hashes]), "\n";
}
