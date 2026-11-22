<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Builders\BuildMode;
use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\RemoteArtisan;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Exceptions\CapabilityUnavailableException;
use Atannex\DeskDeploy\Exceptions\ProcessFailedException;
use Atannex\DeskDeploy\Process\RemoteCommand;
use Atannex\DeskDeploy\Security\CommandValidator;
use Atannex\DeskDeploy\Transfers\PublicDirectoryPublisher;

/**
 * Installs dependencies on the target for remote builds and Git deployments.
 * Local, CI and artifact builds already contain vendor/ and compiled assets.
 */
final class DependencyStage implements PipelineStage
{
    public function __construct(
        private readonly RemoteArtisan $remote,
        private readonly CommandValidator $validator,
        private readonly PublicDirectoryPublisher $publisher,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::DEPENDENCY_INSTALLATION;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $remoteBuild = $context->strategy->name() === 'git' || $context->build?->mode === BuildMode::REMOTE;

        if (! $remoteBuild) {
            return StageOutcome::skipped('Dependencies were built before upload');
        }

        if (! $context->can(DeploymentCapability::COMPOSER)) {
            throw new CapabilityUnavailableException(sprintf(
                'Composer is not available on the server (%s), so dependencies cannot be installed remotely. Use build mode "local" or "ci" instead.',
                $context->capabilities->note(DeploymentCapability::COMPOSER) ?? 'not detected',
            ));
        }

        $arguments = array_map('strval', $context->environment->array('build.php.arguments'));
        $this->remote->composer($context, $arguments === [] ? ['install', '--no-dev', '--optimize-autoloader', '--no-interaction'] : $arguments);
        $messages = ['composer install'];

        if ($this->nodeEnabled($context)) {
            if ($context->can(DeploymentCapability::NODE)) {
                $this->buildFrontend($context);
                $messages[] = 'frontend build';
            } else {
                $context->skip('Frontend build', 'Node.js is not available on the server', 'Build assets locally or in CI and deploy them, or install Node.js on the server.');
            }
        }

        if ($this->publishesPublicDirectory($context)) {
            // The assets were compiled into <path>/public on the server; the
            // web root (public_path) only receives them from there.
            $published = $this->publisher->publishFromServer($context);
            $messages[] = sprintf('public directory published (%d uploaded)', $published->uploaded);
        }

        return StageOutcome::passed(implode(' + ', $messages));
    }

    private function publishesPublicDirectory(DeploymentContext $context): bool
    {
        return $context->build?->mode === BuildMode::REMOTE
            && ! in_array($context->strategy->name(), ['atomic', 'git'], true)
            && $context->environment->publicPath() !== null;
    }

    private function nodeEnabled(DeploymentContext $context): bool
    {
        $setting = $context->environment->get('build.node.enabled', 'auto');
        $packageJson = $context->layout->within($context->applicationPath(), 'package.json');

        if (! $context->connection()->exists($packageJson)) {
            return false;
        }

        if ($setting !== 'auto') {
            return (bool) filter_var($setting, FILTER_VALIDATE_BOOL);
        }

        $package = json_decode($context->connection()->read($packageJson), true);

        return is_array($package) && isset($package['scripts']['build']);
    }

    private function buildFrontend(DeploymentContext $context): void
    {
        $manager = (string) ($context->environment->string('build.node.package_manager') ?? 'npm');
        $install = $context->environment->get('build.node.install_command') ?? ($manager === 'npm' ? 'npm ci' : $manager.' install --frozen-lockfile');
        $build = $context->environment->get('build.node.build_command') ?? $manager.' run build';

        foreach ([$install, $build] as $command) {
            /** @var string|list<string> $command */
            $arguments = $this->validator->arguments($command);
            $context->logger->info(implode(' ', $arguments));
            $result = $context->connection()->execute(RemoteCommand::make($arguments, $context->applicationPath()), $context->environment->commandTimeout());

            if (! $result->successful()) {
                throw ProcessFailedException::fromResult($result, 'Remote frontend build');
            }
        }
    }
}
