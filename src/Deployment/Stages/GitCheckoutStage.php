<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Drivers\Git\GitClient;
use Atannex\DeskDeploy\Exceptions\GitException;
use Atannex\DeskDeploy\Hooks\HookExecutor;
use Atannex\DeskDeploy\Hooks\HookPoint;
use Atannex\DeskDeploy\Releases\Release;
use Atannex\DeskDeploy\Releases\ReleaseRepository;

/**
 * Updates the server checkout: fetch, resolve the requested branch/commit,
 * refuse to overwrite local modifications, check out.
 */
final class GitCheckoutStage implements PipelineStage
{
    public function __construct(
        private readonly ReleaseRepository $releases,
        private readonly HookExecutor $hooks,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::GIT_CHECKOUT;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $environment = $context->environment;
        $connection = $context->connection();
        $path = $environment->path();
        $remote = (string) $environment->string('git.remote', 'origin');
        $repository = $environment->string('git.repository');
        $git = new GitClient($connection, $path, $environment->commandTimeout());

        $this->hooks->run(HookPoint::BEFORE_UPLOAD, $context, $path);

        if (! $git->isRepository()) {
            $this->initialize($git, $repository, $remote);
            $context->logger->info(sprintf('Initialised a Git checkout in %s', $path));
        } elseif ($repository !== null && ($url = $git->remoteUrl($remote)) !== null && $url !== $repository) {
            throw new GitException(sprintf('The server checkout tracks [%s] but git.repository is [%s]. Refusing to deploy a different repository.', $url, $repository));
        }

        $git->fetch($remote);
        $commit = $git->resolve($remote, $context->options->branch ?? $environment->string('git.branch', 'main'), $context->options->commit);
        $previous = $git->head();

        $git->checkout($commit, $environment->boolean('git.discard_local_changes'));
        $context->commit = $commit;

        $release = $context->release();
        $context->release = new Release($release->id, $release->status, $release->createdAt, $release->deploymentId, $commit);
        $this->releases->save($connection, $context->layout, $context->release);

        $this->hooks->run(HookPoint::AFTER_UPLOAD, $context, $path);

        return StageOutcome::passed(sprintf('%s -> %s', $previous === null ? 'new checkout' : substr($previous, 0, 12), substr($commit, 0, 12)));
    }

    private function initialize(GitClient $git, ?string $repository, string $remote): void
    {
        if ($repository === null) {
            throw new GitException('The deployment path is not a Git checkout and git.repository is not configured.');
        }

        $git->initialize($repository, $remote);
    }
}
