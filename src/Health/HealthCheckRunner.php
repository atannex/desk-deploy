<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Health;

use Atannex\DeskDeploy\Checks\CheckResult;
use Atannex\DeskDeploy\Contracts\HealthCheckInterface;
use Atannex\DeskDeploy\Deployment\DeploymentContext;

class HealthCheckRunner
{
    /** @var list<HealthCheckInterface> */
    private array $checks;

    public function __construct(
        FilesystemHealthCheck $files,
        ArtisanHealthCheck $artisan,
        HttpHealthCheck $http,
    ) {
        $this->checks = [$files, $artisan, $http];
    }

    public function add(HealthCheckInterface $check): void
    {
        $this->checks[] = $check;
    }

    /**
     * @return list<CheckResult>
     */
    public function run(DeploymentContext $context): array
    {
        $results = [];

        foreach ($this->checks as $check) {
            if (! $check->applies($context)) {
                continue;
            }

            $result = $check->check($context);
            $results[] = $result;
            $context->logger->info(sprintf('Health check [%s] %s: %s', $result->name, strtoupper($result->status->value), $result->message));

            // Later checks are meaningless once the application is known to be broken.
            if ($result->failed()) {
                break;
            }
        }

        return $results;
    }
}
