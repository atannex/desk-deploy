<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Releases;

use Atannex\DeskDeploy\Exceptions\UnsafePathException;
use Atannex\DeskDeploy\Security\PathValidator;

/**
 * Paths of the deployment directory on the target.
 *
 *   {path}/current -> releases/{id}
 *   {path}/releases/{id}
 *   {path}/shared/{.env,storage}
 *   {path}/.desk-deploy/{releases.json,deploy.lock,manifest.json}
 */
final readonly class ReleaseLayout
{
    public const METADATA_DIRECTORY = '.desk-deploy';

    public function __construct(
        public string $root,
        private PathValidator $paths = new PathValidator,
    ) {}

    public function releases(): string
    {
        return $this->paths->join($this->root, 'releases');
    }

    public function release(string $id): string
    {
        if (! Release::isValidId($id)) {
            throw new UnsafePathException(sprintf('[%s] is not a valid release identifier.', $id));
        }

        return $this->paths->join($this->root, 'releases', $id);
    }

    public function current(): string
    {
        return $this->paths->join($this->root, 'current');
    }

    public function shared(string $relative = ''): string
    {
        return $relative === ''
            ? $this->paths->join($this->root, 'shared')
            : $this->paths->join($this->root, 'shared', $relative);
    }

    public function metadata(string $file = ''): string
    {
        return $file === ''
            ? $this->paths->join($this->root, self::METADATA_DIRECTORY)
            : $this->paths->join($this->root, self::METADATA_DIRECTORY, $file);
    }

    public function within(string $base, string $relative): string
    {
        return $this->paths->join($base, $relative);
    }

    /**
     * Relative symlink target used for "current" so links survive chroots.
     */
    public function currentTarget(string $id): string
    {
        Release::isValidId($id) || throw new UnsafePathException(sprintf('[%s] is not a valid release identifier.', $id));

        return 'releases/'.$id;
    }

    /**
     * Relative target from releases/{id}/{relative} to shared/{relative}.
     */
    public function sharedTarget(string $relative): string
    {
        $relative = $this->paths->relative($relative);
        $depth = substr_count($relative, '/');

        return str_repeat('../', 2 + $depth).'shared/'.$relative;
    }

    /**
     * Extracts the release id from a "current" link target, if it points at a release.
     */
    public function releaseIdFromTarget(?string $target): ?string
    {
        if ($target === null) {
            return null;
        }

        $id = basename(rtrim($target, '/'));

        return Release::isValidId($id) ? $id : null;
    }
}
