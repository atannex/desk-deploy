<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Contracts\PreflightCheck;
use Atannex\DeskDeploy\Drivers\Git\GitClient;

class GitRepositoryCheck implements PreflightCheck
{
    public function name(): string
    {
        return 'Git repository';
    }

    public function run(DiagnosticContext $context): ?CheckResult
    {
        if ($context->strategy->name() !== 'git' || ! $context->connected() || $context->connection === null) {
            return null;
        }

        if (! $context->capabilities?->has(DeploymentCapability::GIT)) {
            return CheckResult::fail($this->name(), 'git is not available on the server.');
        }

        $git = new GitClient($context->connection, $context->environment->path());

        if ($context->connection->isDirectory($context->environment->path()) && $git->isRepository()) {
            $remote = (string) $context->environment->string('git.remote', 'origin');

            return CheckResult::pass($this->name(), sprintf('%s is a Git checkout (%s: %s)', $context->environment->path(), $remote, $git->remoteUrl($remote) ?? 'not configured'));
        }

        if ($context->environment->string('git.repository') === null) {
            return CheckResult::fail($this->name(), sprintf('%s is not a Git checkout and git.repository is not configured for the first clone.', $context->environment->path()));
        }

        return CheckResult::pass($this->name(), sprintf('%s will be cloned from %s on first deployment.', $context->environment->path(), $context->environment->string('git.repository')));
    }
}
