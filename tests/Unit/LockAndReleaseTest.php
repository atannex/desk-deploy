<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Deployment\DeploymentLock;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Drivers\Local\LocalConnection;
use Atannex\DeskDeploy\Exceptions\LockException;
use Atannex\DeskDeploy\Exceptions\UnsafePathException;
use Atannex\DeskDeploy\Releases\Release;
use Atannex\DeskDeploy\Releases\ReleaseLayout;
use Atannex\DeskDeploy\Releases\ReleaseManager;
use Atannex\DeskDeploy\Releases\ReleaseRepository;
use Atannex\DeskDeploy\Releases\ReleaseStatus;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Tests\TestCase;
use DateTimeImmutable;

final class LockAndReleaseTest extends TestCase
{
    public function test_lock_lifecycle(): void
    {
        $app = $this->fixtureEnvironment();
        $manager = $this->app->make(DeploymentManager::class);
        $lock = $this->app->make(DeploymentLock::class);

        $first = $manager->createContext('testing', new DeploymentOptions);
        $first->connection = new LocalConnection($app->target, new SecretRedactor);
        $first->connection->connect();
        $lock->acquire($first);
        $this->assertTrue($first->lockAcquired);
        $this->assertSame($first->id, $lock->inspect($first->connection, $first->layout)['id']);

        $second = $manager->createContext('testing', new DeploymentOptions(force: true));
        $second->connection = $first->connection;

        try {
            $lock->acquire($second);
            $this->fail('A fresh lock must not be broken, even with --force.');
        } catch (LockException $exception) {
            $this->assertStringContainsString('already being deployed', $exception->getMessage());
        }

        // Releasing with the wrong owner never removes someone else's lock.
        $second->lockAcquired = true;
        $lock->release($second);
        $this->assertNotNull($lock->inspect($first->connection, $first->layout));

        $lock->release($first);
        $this->assertNull($lock->inspect($first->connection, $first->layout));
        $this->assertFalse($first->lockAcquired);
    }

    public function test_layout_paths_and_ids(): void
    {
        $layout = new ReleaseLayout('/srv/app');

        $this->assertSame('/srv/app/releases/20261121180000', $layout->release('20261121180000'));
        $this->assertSame('../../shared/storage', $layout->sharedTarget('storage'));
        $this->assertSame('../../../shared/config/app.json', $layout->sharedTarget('config/app.json'));
        $this->assertSame('20261121180000-2', $layout->releaseIdFromTarget('releases/20261121180000-2'));
        $this->assertNull($layout->releaseIdFromTarget('/somewhere/else'));
        $this->assertTrue(Release::isValidId('20261121180000'));
        $this->assertFalse(Release::isValidId('../../etc'));

        $this->expectException(UnsafePathException::class);
        $layout->release('../current');
    }

    public function test_prune_keeps_active_and_recent_successful_releases(): void
    {
        $root = $this->temporaryDirectory('prune');
        $connection = new LocalConnection($root, new SecretRedactor);
        $layout = new ReleaseLayout($root);
        $repository = $this->app->make(ReleaseRepository::class);
        $statuses = [
            '20260101000001' => ReleaseStatus::SUCCEEDED,
            '20260101000002' => ReleaseStatus::SUCCEEDED,
            '20260101000003' => ReleaseStatus::FAILED,
            '20260101000004' => ReleaseStatus::SUCCEEDED,
            '20260101000005' => ReleaseStatus::SUCCEEDED,
        ];

        foreach ($statuses as $id => $status) {
            mkdir($root.'/releases/'.$id, 0755, true);
            $repository->save($connection, $layout, new Release((string) $id, $status, new DateTimeImmutable));
        }

        mkdir($root.'/releases/not-a-release');
        // The active release is an old one (e.g. after a rollback).
        symlink('releases/20260101000001', $root.'/current');
        $repository->activate($connection, $layout, '20260101000001');

        $removed = $this->app->make(ReleaseManager::class)->prune($connection, $layout, 2);

        sort($removed);
        $this->assertSame(['20260101000002', '20260101000003'], $removed);
        $this->assertDirectoryExists($root.'/releases/20260101000001');
        $this->assertDirectoryExists($root.'/releases/20260101000005');
        $this->assertDirectoryExists($root.'/releases/not-a-release');
        $this->assertNull($repository->find($connection, $layout, '20260101000003'));
    }
}
