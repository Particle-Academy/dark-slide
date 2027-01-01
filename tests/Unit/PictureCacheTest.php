<?php

declare(strict_types=1);

foreach (['same' => 1, 'limited' => 1, 'key' => 2, 'reset' => 4] as $mode => $encodes) {
    it('shares stored picture bytes without additional-use charges: ' . $mode, function () use ($mode, $encodes): void {
        $process = new Symfony\Component\Process\Process([PHP_BINARY, __DIR__ . '/../Support/PictureCacheProbe.php', $mode]);
        $process->mustRun();
        $result = json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        expect($result)->toBe(['ok' => true, 'encodes' => $encodes]);
    });
}
