<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Events\DeploymentStageCompleted;
use Atannex\DeskDeploy\Events\DeploymentStageStarted;
use Atannex\DeskDeploy\Exceptions\DeploymentCancelledException;
use Atannex\DeskDeploy\Exceptions\StageFailedException;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Illuminate\Contracts\Events\Dispatcher;
use Throwable;

/**
 * Executes stages in order, timing and recording each one, notifying the
 * observer and dispatching stage events. The first failure stops the run
 * and is re-thrown as a StageFailedException.
 */
class DeploymentPipeline
{
    public function __construct(
        private readonly Dispatcher $events,
        private readonly SecretRedactor $redactor,
    ) {}

    /**
     * @param  list<PipelineStage>  $stages
     */
    public function run(DeploymentContext $context, array $stages): void
    {
        $total = count($stages);

        foreach ($stages as $index => $stage) {
            if ($context->isCancelled()) {
                throw new DeploymentCancelledException('The deployment was cancelled before stage ['.$stage->stage()->label().'].');
            }

            $position = $index + 1;
            $context->observer?->stageStarted($stage->stage(), $position, $total);
            $this->events->dispatch(new DeploymentStageStarted($context->id, $context->environment->name, $stage->stage()));
            $context->logger->debug('Stage started: '.$stage->stage()->label());

            $started = microtime(true);

            try {
                $outcome = $stage->handle($context);
            } catch (Throwable $exception) {
                $message = $this->redactor->redact($exception->getMessage());
                $result = new StageResult($stage->stage(), StageStatus::FAILED, microtime(true) - $started, $message);
                $this->record($context, $result, $position, $total);

                throw new StageFailedException($stage->stage(), $message, $exception);
            }

            $this->record($context, new StageResult(
                $stage->stage(),
                $outcome->status,
                microtime(true) - $started,
                $outcome->message === null ? null : $this->redactor->redact($outcome->message),
                array_map($this->redactor->redact(...), $outcome->warnings),
            ), $position, $total);

            foreach ($outcome->warnings as $warning) {
                $context->warn($warning);
            }
        }
    }

    private function record(DeploymentContext $context, StageResult $result, int $position, int $total): void
    {
        $context->stages[] = $result;
        $context->observer?->stageFinished($result, $position, $total);
        $this->events->dispatch(new DeploymentStageCompleted($context->id, $context->environment->name, $result));
        $context->logger->debug(sprintf('Stage %s: %s', $result->status->value, $result->stage->label()));
    }
}
