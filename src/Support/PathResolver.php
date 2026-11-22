<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Support;

use Atannex\DeskDeploy\Exceptions\UnsafePathException;
use Atannex\DeskDeploy\Security\PathValidator;

final class PathResolver
{
    public function __construct(
        private readonly PathValidator $paths = new PathValidator,
    ) {}

    /**
     * Relative path that leads from directory $from to $to. Both must be
     * absolute, or both relative to the same base (e.g. the FTP login directory).
     */
    public function relative(string $from, string $to): string
    {
        $from = $this->paths->normalize($from);
        $to = $this->paths->normalize($to);

        if (str_starts_with($from, '/') !== str_starts_with($to, '/')) {
            throw new UnsafePathException(sprintf('Cannot compute a relative path between [%s] and [%s]: use two absolute or two relative paths.', $from, $to));
        }

        $fromParts = array_values(array_filter(explode('/', $from), static fn (string $p): bool => $p !== '' && $p !== '.'));
        $toParts = array_values(array_filter(explode('/', $to), static fn (string $p): bool => $p !== '' && $p !== '.'));

        while ($fromParts !== [] && $toParts !== [] && $fromParts[0] === $toParts[0]) {
            array_shift($fromParts);
            array_shift($toParts);
        }

        $relative = implode('/', [...array_fill(0, count($fromParts), '..'), ...$toParts]);

        return $relative === '' ? '.' : $relative;
    }
}
