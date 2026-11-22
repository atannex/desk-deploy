<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

enum DeploymentStatus: string
{
    case RUNNING = 'running';
    case SUCCEEDED = 'succeeded';
    /** All mandatory work succeeded, but some configured operations could not run on the target. */
    case COMPLETED_WITH_WARNINGS = 'completed_with_warnings';
    case FAILED = 'failed';
    /** The deployment failed after activation and the previous release was restored. */
    case ROLLED_BACK = 'rolled_back';
    case CANCELLED = 'cancelled';
    case DRY_RUN = 'dry_run';

    public function successful(): bool
    {
        return in_array($this, [self::SUCCEEDED, self::COMPLETED_WITH_WARNINGS, self::DRY_RUN], true);
    }

    /**
     * @param  string  $type  the operation: deploy, rollback or cleanup
     */
    public function label(string $type = 'deploy'): string
    {
        $label = match ($this) {
            self::RUNNING => 'Running',
            self::SUCCEEDED => 'Deployment successful',
            self::COMPLETED_WITH_WARNINGS => 'Deployment completed with warnings',
            self::FAILED => 'Deployment failed',
            self::ROLLED_BACK => 'Deployment failed and was rolled back',
            self::CANCELLED => 'Deployment cancelled',
            self::DRY_RUN => 'Dry run completed',
        };

        return match ($type) {
            'rollback', 'cleanup' => preg_replace('/^Deployment\b/', ucfirst($type), $label) ?? $label,
            default => $label,
        };
    }
}
