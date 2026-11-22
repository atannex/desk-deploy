<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Drivers\Ftp;

use Atannex\DeskDeploy\Support\RemoteEntry;

/**
 * Parses FTP directory listings: machine readable MLSD output (RFC 3659)
 * and the common Unix "ls -l" style LIST output.
 */
final class FtpListingParser
{
    /**
     * @return list<RemoteEntry>
     */
    public static function mlsd(string $listing, string $directory): array
    {
        $entries = [];

        foreach (preg_split('/\R/', $listing) ?: [] as $line) {
            if (trim($line) === '' || ! str_contains($line, ' ')) {
                continue;
            }

            [$facts, $name] = explode(' ', $line, 2);
            $values = [];

            foreach (explode(';', $facts) as $fact) {
                if (str_contains($fact, '=')) {
                    [$key, $value] = explode('=', $fact, 2);
                    $values[strtolower($key)] = $value;
                }
            }

            $type = strtolower($values['type'] ?? 'file');

            if (in_array($type, ['cdir', 'pdir'], true) || $name === '.' || $name === '..') {
                continue;
            }

            $entries[] = new RemoteEntry(
                $name,
                self::join($directory, $name),
                match (true) {
                    $type === 'dir' => 'dir',
                    str_contains($type, 'symlink') || str_contains($type, 'slink') => 'link',
                    default => 'file',
                },
                isset($values['size']) ? (int) $values['size'] : null,
                isset($values['modify']) ? self::mlsdTime($values['modify']) : null,
            );
        }

        return $entries;
    }

    /**
     * @return list<RemoteEntry>
     */
    public static function unix(string $listing, string $directory): array
    {
        $entries = [];
        $pattern = '/^([\-dlbcps])[rwxsStT\-]{9}[+@.]?\s+\d+\s+\S+\s+\S+\s+(\d+)\s+(\w{3}\s+\d{1,2}\s+(?:\d{1,2}:\d{2}|\d{4}))\s+(.+)$/';

        foreach (preg_split('/\R/', $listing) ?: [] as $line) {
            if (preg_match($pattern, trim($line), $matches) !== 1) {
                continue;
            }

            $name = $matches[4];

            if ($matches[1] === 'l' && str_contains($name, ' -> ')) {
                $name = explode(' -> ', $name, 2)[0];
            }

            if ($name === '.' || $name === '..') {
                continue;
            }

            $timestamp = strtotime($matches[3]);

            $entries[] = new RemoteEntry(
                $name,
                self::join($directory, $name),
                match ($matches[1]) {
                    'd' => 'dir',
                    'l' => 'link',
                    default => 'file',
                },
                (int) $matches[2],
                $timestamp === false ? null : $timestamp,
            );
        }

        return $entries;
    }

    private static function mlsdTime(string $value): ?int
    {
        $date = \DateTimeImmutable::createFromFormat('YmdHis', substr($value, 0, 14), new \DateTimeZone('UTC'));

        return $date === false ? null : $date->getTimestamp();
    }

    private static function join(string $directory, string $name): string
    {
        return ($directory === '' || $directory === '.' ? '' : rtrim($directory, '/').'/').$name;
    }
}
