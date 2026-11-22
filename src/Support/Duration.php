<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Support;

final class Duration
{
    public static function format(float $seconds): string
    {
        if ($seconds < 1) {
            return sprintf('%dms', (int) round($seconds * 1000));
        }

        if ($seconds < 60) {
            return sprintf('%.1fs', $seconds);
        }

        $minutes = intdiv((int) $seconds, 60);

        return sprintf('%dm %02ds', $minutes, (int) $seconds % 60);
    }

    public static function bytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = (float) $bytes;
        $unit = 0;

        while ($size >= 1024 && $unit < count($units) - 1) {
            $size /= 1024;
            $unit++;
        }

        return $unit === 0 ? sprintf('%d B', $bytes) : sprintf('%.1f %s', $size, $units[$unit]);
    }
}
