<?php

declare(strict_types=1);

namespace DarkSlide\Tests\Support;

use DarkSlide\Agent;
use ZipArchive;

final class SharedReadParts
{
    public static function bytes(int $slides = 3, string $notes = 'Shared notes', int $points = 2): string
    {
        $deck = ['id' => 'shared-parts', 'title' => 'Shared parts', 'theme' => ['name' => 'default'], 'slides' => []];
        for ($i = 1; $i <= $slides; $i++) {
            $deck['slides'][] = ['id' => 's'.$i, 'layout' => 'blank', 'notes' => $notes, 'elements' => [[
                'id' => 'chart-'.$i, 'type' => 'chart', 'x' => 0.1, 'y' => 0.1, 'w' => 0.8, 'h' => 0.6,
                'option' => ['xAxis' => ['data' => array_map(static fn (int $n): string => 'Point '.$n, range(1, $points))],
                    'series' => [['type' => 'bar', 'data' => range(1, $points)]]],
            ]]];
        }

        return self::change(Agent::toBytes($deck), static function (ZipArchive $zip) use ($slides): void {
            for ($i = 1; $i <= $slides; $i++) {
                $part = 'ppt/slides/_rels/slide'.$i.'.xml.rels';
                $xml = (string) $zip->getFromName($part);
                $xml = preg_replace('~notesSlides/notesSlide[0-9]+\.xml~', 'notesSlides/notesSlide1.xml', $xml);
                $xml = preg_replace('~charts/chart[0-9]+\.xml~', 'charts/chart1.xml', $xml);
                $zip->addFromString($part, $xml);
            }
        });
    }

    public static function change(string $bytes, callable $change): string
    {
        $file = tempnam(sys_get_temp_dir(), 'shared-read-');
        file_put_contents($file, $bytes);
        $zip = new ZipArchive;
        try {
            if ($zip->open($file) !== true) {
                throw new \RuntimeException('Cannot open the shared-part fixture.');
            }
            $change($zip);
            $zip->close();

            return (string) file_get_contents($file);
        } finally {
            unlink($file);
        }
    }

    public static function parts(string $bytes): array
    {
        $parts = [];
        self::change($bytes, static function (ZipArchive $zip) use (&$parts): void {
            $parts['notes'] = (string) $zip->getFromName('ppt/notesSlides/notesSlide1.xml');
            $parts['chart'] = (string) $zip->getFromName('ppt/charts/chart1.xml');
        });

        return $parts;
    }
}
