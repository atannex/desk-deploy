<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Builders\BuildMode;
use Atannex\DeskDeploy\Builders\BuildWorkspace;
use Atannex\DeskDeploy\Builders\NodeBuilder;
use Atannex\DeskDeploy\Contracts\PreflightCheck;
use Atannex\DeskDeploy\Deployment\DeploymentLogger;
use Atannex\DeskDeploy\Process\ProcessRunner;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Psr\Log\NullLogger;

/**
 * Tools the selected build needs on this machine: composer, the frontend
 * package manager, git.
 */
class LocalToolsCheck implements PreflightCheck
{
    public function __construct(
        private readonly ProcessRunner $runner,
        private readonly NodeBuilder $node,
        private readonly SecretRedactor $redactor,
    ) {}

    public function name(): string
    {
        return 'Build tools';
    }

    public function run(DiagnosticContext $context): ?CheckResult
    {
        $environment = $context->environment;
        $needed = [];

        if ($context->usesGitRef || $environment->string('build.source') === 'git' || $environment->boolean('transfer.respect_gitignore')) {
            $needed[] = 'git';
        }

        if ($context->buildMode === BuildMode::LOCAL) {
            if ($environment->boolean('build.php.enabled', true)) {
                $needed[] = (string) $environment->string('build.php.command', 'composer');
            }

            $workspace = new BuildWorkspace(base_path(), $environment, new DeploymentLogger(new NullLogger, $this->redactor));

            if ($this->node->enabled($workspace)) {
                $needed[] = $this->node->packageManager($workspace);
            }
        }

        if ($needed === []) {
            return null;
        }

        $missing = array_values(array_filter(array_unique($needed), fn (string $tool): bool => $this->runner->find($tool) === null));

        if ($missing !== []) {
            return CheckResult::fail(
                $this->name(),
                'Not found locally: '.implode(', ', $missing),
                'Install the missing tools, or build in CI (build mode "ci") / use a prebuilt artifact.',
            );
        }

        return CheckResult::pass($this->name(), 'Available: '.implode(', ', array_unique($needed)));
    }
}
