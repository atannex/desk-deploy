<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Configuration\ConfigurationValidator;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Exceptions\ConfigurationException;

final class ValidateConfigurationStage implements PipelineStage
{
    public function __construct(
        private readonly ConfigurationValidator $validator,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::CONFIGURATION_VALIDATION;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $result = $this->validator->validate($context->environment);

        if (! $result->passes()) {
            throw new ConfigurationException("Invalid configuration for [{$context->environment->name}]:\n - ".implode("\n - ", $result->errors));
        }

        return $result->warnings === []
            ? StageOutcome::passed()
            : StageOutcome::warning('Configuration is valid with warnings', $result->warnings);
    }
}
