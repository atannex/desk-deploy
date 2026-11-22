<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Tests\TestCase;
use Atannex\DeskDeploy\Transfers\ExclusionMatcher;
use Atannex\DeskDeploy\Transfers\FileSynchronizer;

final class FileSynchronizerTest extends TestCase
{
    public function test_plan_against_a_previous_manifest(): void
    {
        $root = $this->temporaryDirectory('sync');
        foreach (['a.php' => 'same', 'b.php' => 'changed', 'c.php' => 'new', '.env' => 'secret', 'storage/x.log' => 'log'] as $file => $contents) {
            @mkdir(dirname($root.'/'.$file), 0755, true);
            file_put_contents($root.'/'.$file, $contents);
        }
        symlink('/etc', $root.'/link');

        $synchronizer = $this->app->make(FileSynchronizer::class);
        $index = $synchronizer->scan($root, new ExclusionMatcher(['/.env']));

        $this->assertSame(['a.php', 'b.php', 'c.php', 'storage/x.log'], array_keys($index->files));
        $this->assertSame(['link'], $index->symlinks);
        $this->assertSame(['.env'], $index->excluded);

        $previous = [
            'a.php' => ['hash' => $index->files['a.php']->hash, 'size' => 4],
            'b.php' => ['hash' => 'old', 'size' => 3],
            'gone.php' => ['hash' => 'x', 'size' => 1],
            'storage/old.log' => ['hash' => 'x', 'size' => 1],
        ];

        $plan = $synchronizer->plan($index, $previous, ['storage/'], true);

        $this->assertSame(['c.php'], array_map(fn ($f) => $f->path, $plan->uploads));
        $this->assertSame(['b.php'], array_map(fn ($f) => $f->path, $plan->replacements));
        $this->assertSame(1, $plan->unchanged);
        $this->assertSame(['gone.php'], $plan->deletions, 'Protected paths are never deleted');
        $this->assertSame(['storage/x.log'], $plan->protected);
        $this->assertSame(10, $plan->transferBytes());

        $withoutDeletion = $synchronizer->plan($index, $previous, ['storage/'], false);
        $this->assertSame([], $withoutDeletion->deletions);
    }
}
