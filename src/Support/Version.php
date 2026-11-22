<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Support;

final class Version
{
    /**
     * Extracts the first semantic-looking version from free text such as "PHP 8.3.4 (cli)".
     */
    public static function extract(string $text): ?string
    {
        return preg_match('/(\d+\.\d+(?:\.\d+)?)/', $text, $matches) === 1 ? $matches[1] : null;
    }

    public static function satisfies(string $version, string $minimum): bool
    {
        return version_compare(self::normalize($version), self::normalize($minimum), '>=');
    }

    private static function normalize(string $version): string
    {
        return self::extract($version) ?? $version;
    }
}
