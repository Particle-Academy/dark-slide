<?php

declare(strict_types=1);

use DarkSlide\Agent;
use DarkSlide\DarkSlide;
use DarkSlide\Writer\PptxWriter;

it('never incorporates a document-named marker file through any address field', function (string $address): void {
    withLocalPictures(function (string $dir) use ($address): void {
        $marker = 'private-marker-'.bin2hex(random_bytes(12));
        $path = $dir.'/allowed/marker.png';
        file_put_contents($path, $marker);
        $src = match ($address) {
            'path' => $path,
            'file' => 'file://'.$path,
            default => 'http://127.0.0.1:9/marker.png',
        };
        $deck = localPictureDeck($src);
        $slide = &$deck['slides'][0];
        $slide['background'] = ['image' => $src];
        $slide['notes'] = $src;
        $slide['elements'][] = ['id' => 'embed', 'type' => 'embed', 'x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5, 'src' => $src];
        $slide['elements'][] = ['id' => 'text', 'type' => 'text', 'x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5, 'content' => $src, 'href' => $src];
        $slide['elements'][] = ['id' => 'code', 'type' => 'code', 'x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5, 'code' => $src];
        $slide['elements'][] = ['id' => 'chart', 'type' => 'chart', 'x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5, 'src' => $src,
            'option' => ['title' => ['text' => $src], 'series' => [['type' => 'bar', 'data' => [3, 5]]]]];
        unset($slide);
        expect(Agent::validate($deck))->toBe([]);
        LocalPictureIo::$enabled = true;
        LocalPictureIo::$watched = [$path, $src];
        LocalPictureIo::$calls = 0;
        try {
            foreach (localPictureParts(Agent::toBytes($deck)) as $part) {
                expect($part)->not->toContain($marker);
            }
            expect(localPictureMedia(Agent::toBytes($deck)))->toBe([])
                ->and(LocalPictureIo::$calls)->toBe(0);
        } finally {
            LocalPictureIo::$enabled = false;
        }
    });
})->with(['path', 'file', 'internal address']);

it('forwards folder permission through stream, disk and constructor APIs', function (): void {
    withLocalPictures(function (string $dir, array $pictures): void {
        $deck = localPictureDeck('red.png');
        $options = ['allowLocalImages' => $dir.'/allowed'];
        $stream = Agent::toStream($deck, $options);
        try {
            expect(localPictureMedia(stream_get_contents($stream)))->toBe([$pictures['red']]);
        } finally {
            fclose($stream);
        }
        $path = $dir.'/result.pptx';
        try {
            Agent::write($deck, $path, $options);
            expect(localPictureMedia(file_get_contents($path)))->toBe([$pictures['red']]);
        } finally {
            @unlink($path);
        }
        expect(localPictureMedia((new PptxWriter(allowLocalImages: $dir.'/allowed'))->toBytes($deck)))->toBe([$pictures['red']]);
        $host = new DarkSlide(allowLocalImages: $dir.'/allowed');
        expect(localPictureMedia($host->toBytes($deck)))->toBe([$pictures['red']])
            ->and(localPictureMedia($host->toBytes($deck, ['allowLocalImages' => false])))->toBe([]);
    });
});
