<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Contracts\TransferDriver;
use Atannex\DeskDeploy\Exceptions\LockException;
use Atannex\DeskDeploy\Releases\ReleaseLayout;
use Atannex\DeskDeploy\Support\Filesystem;
use Throwable;

/**
 * Prevents concurrent deployments of the same environment.
 *
 * Two locks are taken:
 *  - a local lock file created with exclusive-create semantics, which stops
 *    two processes on this machine from racing each other;
 *  - a lock file on the target (.desk-deploy/deploy.lock), which stops
 *    deployments started from different machines or CI runners. Remote
 *    protocols offer no exclusive create, so the remote lock is written and
 *    then read back to confirm ownership.
 *
 * Locks older than "lock.stale_after" seconds are reported as stale and are
 * only broken when the deployment is forced.
 */
class DeploymentLock
{
    public function __construct(
        private readonly ConfigurationRepository $configuration,
        private readonly Filesystem $files,
    ) {}

    public function acquire(DeploymentContext $context): void
    {
        $owner = $this->owner($context);

        $this->acquireLocal($context, $owner);

        try {
            $this->acquireRemote($context->connection(), $context->layout, $context, $owner);
        } catch (Throwable $exception) {
            $this->releaseLocal($context);

            throw $exception;
        }

        $context->lockAcquired = true;
    }

    public function release(DeploymentContext $context): void
    {
        if (! $context->lockAcquired) {
            return;
        }

        $errors = [];

        try {
            if ($context->connection !== null && $context->connection->isConnected()) {
                $this->releaseRemote($context->connection, $context->layout, $context->id);
            }
        } catch (Throwable $exception) {
            $errors[] = $exception->getMessage();
        }

        $this->releaseLocal($context);
        $context->lockAcquired = false;

        if ($errors !== []) {
            throw new LockException('The remote deployment lock could not be released: '.implode('; ', $errors).' Remove '.$context->layout->metadata('deploy.lock').' manually once no deployment is running.');
        }
    }

    /**
     * Reads the current remote lock, if any.
     *
     * @return array<string, mixed>|null
     */
    public function inspect(TransferDriver $target, ReleaseLayout $layout): ?array
    {
        $path = $layout->metadata('deploy.lock');

        if (! $target->exists($path)) {
            return null;
        }

        $data = json_decode($target->read($path), true);

        return is_array($data) ? $data : ['id' => 'unknown'];
    }

    /**
     * @param  array<string, mixed>  $owner
     */
    private function acquireLocal(DeploymentContext $context, array $owner): void
    {
        $path = $this->localPath($context->environment->name);
        $this->files->ensureDirectory(dirname($path));

        // Second attempt only happens after a stale lock was broken.
        foreach ([0, 1] as $attempt) {
            $handle = @fopen($path, 'x');

            if ($handle !== false) {
                fwrite($handle, (string) json_encode($owner, JSON_PRETTY_PRINT));
                fclose($handle);

                return;
            }

            $existing = json_decode((string) @file_get_contents($path), true);
            $existing = is_array($existing) ? $existing : [];

            if ($attempt === 0 && $this->isStale($existing) && $context->options->force) {
                $context->warn('Breaking a stale local deployment lock held by '.$this->describe($existing).'.');
                @unlink($path);

                continue;
            }

            throw new LockException($this->conflictMessage($context->environment->name, $existing, 'locally'));
        }
    }

    /**
     * @param  array<string, mixed>  $owner
     */
    private function acquireRemote(TransferDriver $target, ReleaseLayout $layout, DeploymentContext $context, array $owner): void
    {
        $existing = $this->inspect($target, $layout);

        if ($existing !== null) {
            if (! ($this->isStale($existing) && $context->options->force)) {
                throw new LockException($this->conflictMessage($context->environment->name, $existing, 'on the server'));
            }

            $context->warn('Breaking a stale remote deployment lock held by '.$this->describe($existing).'.');
        }

        $target->makeDirectory($layout->metadata());
        $target->put($layout->metadata('deploy.lock'), (string) json_encode($owner, JSON_PRETTY_PRINT));

        $written = $this->inspect($target, $layout);

        if (($written['id'] ?? null) !== $owner['id']) {
            throw new LockException(sprintf('Another deployment of [%s] acquired the server lock at the same time. Try again.', $context->environment->name));
        }
    }

    private function releaseRemote(TransferDriver $target, ReleaseLayout $layout, string $id): void
    {
        $existing = $this->inspect($target, $layout);

        // Never remove a lock that belongs to someone else.
        if ($existing !== null && ($existing['id'] ?? null) === $id) {
            $target->delete($layout->metadata('deploy.lock'));
        }
    }

    private function releaseLocal(DeploymentContext $context): void
    {
        $path = $this->localPath($context->environment->name);
        $existing = json_decode((string) @file_get_contents($path), true);

        if (is_array($existing) && ($existing['id'] ?? null) === $context->id) {
            @unlink($path);
        }
    }

    /**
     * @return array{id: string, environment: string, owner: string, pid: int, acquired_at: int, ci: string|null}
     */
    private function owner(DeploymentContext $context): array
    {
        $ci = getenv('GITHUB_RUN_ID');

        return [
            'id' => $context->id,
            'environment' => $context->environment->name,
            'owner' => get_current_user().'@'.(gethostname() ?: 'unknown'),
            'pid' => getmypid() ?: 0,
            'acquired_at' => time(),
            'ci' => $ci === false ? null : 'github-actions run '.$ci,
        ];
    }

    /**
     * @param  array<string, mixed>  $lock
     */
    private function isStale(array $lock): bool
    {
        $staleAfter = $this->configuration->lockStaleAfter();
        $acquired = is_numeric($lock['acquired_at'] ?? null) ? (int) $lock['acquired_at'] : 0;

        return $acquired === 0 || time() - $acquired > $staleAfter;
    }

    /**
     * @param  array<string, mixed>  $lock
     */
    private function describe(array $lock): string
    {
        $owner = is_string($lock['owner'] ?? null) ? $lock['owner'] : 'an unknown process';
        $acquired = is_numeric($lock['acquired_at'] ?? null) ? date('Y-m-d H:i:s', (int) $lock['acquired_at']) : 'an unknown time';

        return sprintf('%s since %s', $owner, $acquired);
    }

    /**
     * @param  array<string, mixed>  $lock
     */
    private function conflictMessage(string $environment, array $lock, string $where): string
    {
        $message = sprintf('Environment [%s] is already being deployed (lock held %s by %s).', $environment, $where, $this->describe($lock));

        return $this->isStale($lock)
            ? $message.' The lock looks stale; re-run with --force to break it.'
            : $message.' Wait for that deployment to finish.';
    }

    private function localPath(string $environment): string
    {
        return $this->configuration->storagePath('locks/'.preg_replace('/[^A-Za-z0-9_.-]/', '_', $environment).'.lock');
    }
}
