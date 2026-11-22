<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Contracts;

use Atannex\DeskDeploy\History\DeploymentRecord;

/**
 * Persists the history of deployments.
 */
interface DeploymentRepository
{
    public function record(DeploymentRecord $record): void;

    /**
     * @return list<DeploymentRecord> newest first
     */
    public function forEnvironment(string $environment, int $limit = 20): array;

    public function latest(string $environment): ?DeploymentRecord;
}
