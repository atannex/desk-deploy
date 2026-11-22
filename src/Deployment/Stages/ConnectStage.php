<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Capabilities\CapabilityDetector;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Drivers\DriverManager;
use Atannex\DeskDeploy\Exceptions\ConnectionException;
use Atannex\DeskDeploy\Exceptions\HostKeyVerificationException;
use Throwable;

/**
 * Opens the connection (with retries for transient network errors) and
 * detects the target's capabilities.
 */
final class ConnectStage implements PipelineStage
{
    public function __construct(
        private readonly DriverManager $drivers,
        private readonly CapabilityDetector $detector,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::CONNECTION;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $connection = $this->drivers->driver($context->environment->driver())->createConnection($context->environment);
        $attempts = max(1, $context->environment->integer('connection.retries', 2) + 1);

        for ($attempt = 1; ; $attempt++) {
            try {
                $connection->connect();

                break;
            } catch (HostKeyVerificationException $exception) {
                // Never retry a host key problem.
                throw $exception;
            } catch (Throwable $exception) {
                if ($attempt >= $attempts || ! $exception instanceof ConnectionException) {
                    throw $exception;
                }

                $context->logger->warning(sprintf('Connection attempt %d/%d failed: %s', $attempt, $attempts, $exception->getMessage()));
                sleep(min(10, 2 * $attempt));
            }
        }

        $context->connection = $connection;
        $context->capabilities = $this->detector->detect($connection, $context->environment, ! $context->options->dryRun);

        return StageOutcome::passed($connection->describe());
    }
}
