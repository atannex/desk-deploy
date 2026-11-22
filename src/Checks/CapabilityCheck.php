<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Builders\BuildMode;
use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Contracts\PreflightCheck;

/**
 * Compares what the strategy and configuration need with what the target can do.
 */
class CapabilityCheck implements PreflightCheck
{
    public function name(): string
    {
        return 'Capabilities';
    }

    public function run(DiagnosticContext $context): ?CheckResult
    {
        $report = $context->capabilities;

        if ($report === null) {
            return null;
        }

        $required = $context->strategy->requiredCapabilities($context->environment);

        if ($context->buildMode === BuildMode::REMOTE) {
            $required[] = DeploymentCapability::REMOTE_EXECUTION;
            $required[] = DeploymentCapability::COMPOSER;
        }

        $missing = [];

        foreach (array_unique($required, SORT_REGULAR) as $capability) {
            // Unknown (not probed in a dry run) is not treated as missing.
            if ($report->isKnown($capability) && ! $report->has($capability)) {
                $missing[] = $capability->label().($report->note($capability) !== null ? ' ('.$report->note($capability).')' : '');
            }
        }

        if ($missing !== []) {
            return CheckResult::fail(
                $this->name(),
                sprintf('The %s strategy cannot run on this target. Missing: %s', $context->strategy->name(), implode('; ', $missing)),
                $context->strategy->name() === 'atomic' ? 'Use the in_place strategy for hosts without symbolic links or shell access.' : null,
            );
        }

        $unavailable = [];

        if (! $report->has(DeploymentCapability::REMOTE_EXECUTION)) {
            if ($context->environment->boolean('migrations.enabled', true)) {
                $unavailable[] = 'migrations';
            }

            if ($context->environment->boolean('optimize.enabled', true)) {
                $unavailable[] = 'optimization';
            }

            if ($context->environment->boolean('maintenance.enabled')) {
                $unavailable[] = 'maintenance mode';
            }
        }

        if ($context->environment->boolean('storage_link', true) && $report->isKnown(DeploymentCapability::SYMLINKS) && ! $report->has(DeploymentCapability::SYMLINKS)) {
            $unavailable[] = 'storage link';
        }

        $available = array_keys(array_filter($report->toArray(), static fn (?bool $v): bool => $v === true));

        if ($unavailable !== []) {
            return CheckResult::warn(
                $this->name(),
                'Configured but not possible on this target: '.implode(', ', $unavailable),
                'These operations will be reported as manual actions after deployment.',
            );
        }

        return CheckResult::pass($this->name(), implode(', ', $available));
    }
}
