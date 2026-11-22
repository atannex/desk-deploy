<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Tests\TestCase;
use Atannex\DeskDeploy\Transfers\ExclusionMatcher;

final class ExclusionMatcherTest extends TestCase
{
    private function defaults(): ExclusionMatcher
    {
        return new ExclusionMatcher(config('desk-deploy.transfer.exclude'), config('desk-deploy.transfer.include'));
    }

    public function test_default_rules(): void
    {
        $matcher = $this->defaults();

        foreach (['.env', '.env.production', '.git/HEAD', 'node_modules/x/y.js', 'resources/js/node_modules/a.js', 'tests/Unit/X.php', 'storage/logs/laravel.log', 'storage/app/public/photo.jpg', 'bootstrap/cache/config.php', 'bootstrap/cache/routes-v7.php', 'public/hot', '.DS_Store', 'app/.DS_Store'] as $path) {
            $this->assertTrue($matcher->isExcluded($path), $path.' should be excluded');
        }

        foreach (['.env.example', 'app/Models/User.php', 'storage/framework/views/.gitignore', 'bootstrap/cache/packages.php', 'public/index.php', 'resources/views/tests/show.blade.php', 'vendor/autoload.php', 'app/Tests/Helper.php'] as $path) {
            $this->assertFalse($matcher->isExcluded($path), $path.' should be included');
        }
    }

    public function test_glob_semantics(): void
    {
        $matcher = new ExclusionMatcher(['*.log', '/docs/', 'build/**/*.map', 'file?.txt', '[ab].php']);

        $this->assertTrue($matcher->isExcluded('deep/a.log'));
        $this->assertTrue($matcher->isExcluded('docs/index.md'));
        $this->assertFalse($matcher->isExcluded('app/docs/index.md'));
        $this->assertTrue($matcher->isExcluded('build/js/x/app.js.map'));
        $this->assertTrue($matcher->isExcluded('build/app.js.map'));
        $this->assertTrue($matcher->isExcluded('file1.txt'));
        $this->assertFalse($matcher->isExcluded('file10.txt'));
        $this->assertTrue($matcher->isExcluded('a.php'));
        $this->assertFalse($matcher->isExcluded('c.php'));
    }

    public function test_directory_only_patterns_and_pruning(): void
    {
        $matcher = new ExclusionMatcher(['cache/', '/storage/**'], ['/storage/**/.gitignore']);

        $this->assertFalse($matcher->isExcluded('cache', false));
        $this->assertTrue($matcher->isExcluded('cache', true));
        $this->assertTrue($matcher->isExcluded('cache/file'));
        $this->assertTrue($matcher->canPrune('cache'));
        $this->assertFalse($matcher->canPrune('storage/app'), 'An include may match below storage/');
    }

    public function test_forced_patterns_beat_includes(): void
    {
        $matcher = new ExclusionMatcher([], ['**/.gitignore'], ['/storage/desk-deploy/']);

        $this->assertTrue($matcher->isExcluded('storage/desk-deploy/builds/x/.gitignore'));
        $this->assertTrue($matcher->canPrune('storage/desk-deploy'));
    }
}
