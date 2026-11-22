<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Builders\BuildManager;
use Atannex\DeskDeploy\Checks\CheckStatus;
use Atannex\DeskDeploy\Checks\DiagnosticContext;
use Atannex\DeskDeploy\Checks\PreflightManager;
use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Exceptions\DeploymentException;

final class PreflightStage implements PipelineStage
{
    public function __construct(
        private readonly PreflightManager $preflight,
        private readonly BuildManager $builds,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::PREFLIGHT;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $results = $this->preflight->run(new DiagnosticContext(
            $context->environment,
            $context->strategy,
            $this->builds->resolveMode($context->environment, $context->options->buildMode),
            $context->connection,
            $context->capabilities,
            allowWrites: ! $context->options->dryRun,
            usesGitRef: $context->options->branch !== null || $context->options->commit !== null,
        ));

        $failures = [];
        $warnings = [];

        foreach ($results as $result) {
            $context->logger->debug(sprintf('[%s] %s: %s', strtoupper($result->status->value), $result->name, $result->message));
            $line = $result->name.': '.$result->message.($result->hint !== null ? ' — '.$result->hint : '');

            if ($result->status === CheckStatus::FAIL) {
                $failures[] = $line;
            } elseif ($result->status === CheckStatus::WARN) {
                $warnings[] = $line;
            }
        }

        if ($failures !== []) {
            throw new DeploymentException("Preflight checks failed:\n - ".implode("\n - ", $failures));
        }

        return $warnings === []
            ? StageOutcome::passed(sprintf('%d checks passed', count($results)))
            : StageOutcome::warning(sprintf('%d checks, %d warning(s)', count($results), count($warnings)), $warnings);
    }
}
