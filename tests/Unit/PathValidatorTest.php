<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Exceptions\UnsafePathException;
use Atannex\DeskDeploy\Security\PathValidator;
use Atannex\DeskDeploy\Support\PathResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PathValidatorTest extends TestCase
{
    public function test_normalizes_paths(): void
    {
        $paths = new PathValidator;

        $this->assertSame('/var/www/app', $paths->normalize('/var//www/./app/'));
        $this->assertSame('domains/site', $paths->normalize('./domains/site'));
        $this->assertSame('/var/www/app/releases/1', $paths->join('/var/www/app', 'releases', '1'));
        $this->assertSame('site/.env', $paths->join('site', '.env'));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unsafe(): array
    {
        return [
            'parent reference' => ['/var/www/../../etc'],
            'nul byte' => ["/var/www\0/x"],
            'backslash' => ['C:\\Windows'],
            'empty' => [''],
        ];
    }

    #[DataProvider('unsafe')]
    public function test_rejects_unsafe_paths(string $path): void
    {
        $this->expectException(UnsafePathException::class);
        (new PathValidator)->normalize($path);
    }

    public function test_join_cannot_escape_the_base(): void
    {
        $this->expectException(UnsafePathException::class);
        (new PathValidator)->join('/var/www/app', '../other');
    }

    public function test_relative_rejects_absolute_and_drive_paths(): void
    {
        $paths = new PathValidator;

        foreach (['/etc/passwd', 'C:/x', '.'] as $path) {
            try {
                $paths->relative($path);
                $this->fail($path.' should be rejected');
            } catch (UnsafePathException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_within_and_deletable_guards(): void
    {
        $paths = new PathValidator;

        $this->assertSame('/srv/app/releases/1', $paths->within('/srv/app', '/srv/app/releases/1'));
        $this->assertSame('/srv/app/releases/1', $paths->assertDeletable('/srv/app/releases', '/srv/app/releases/1'));

        foreach ([['/srv/app', '/srv/application'], ['/srv/app/releases', '/srv/app/releases'], ['/srv/app', '/srv']] as [$base, $path]) {
            try {
                $paths->assertDeletable($base, $path);
                $this->fail("$path should not be deletable within $base");
            } catch (UnsafePathException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_relative_path_resolution(): void
    {
        $resolver = new PathResolver;

        $this->assertSame('../laravel', $resolver->relative('/home/u/public_html', '/home/u/laravel'));
        $this->assertSame('../../app/storage', $resolver->relative('/a/b/c', '/a/app/storage'));
        $this->assertSame('app', $resolver->relative('domains', 'domains/app'));

        $this->expectException(UnsafePathException::class);
        $resolver->relative('/abs', 'rel');
    }
}
