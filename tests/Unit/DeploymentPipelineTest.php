<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Deployment\DeploymentPipeline;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Deployment\StageStatus;
use Atannex\DeskDeploy\Events\DeploymentStageCompleted;
use Atannex\DeskDeploy\Events\DeploymentStageStarted;
use Atannex\DeskDeploy\Exceptions\DeploymentCancelledException;
use Atannex\DeskDeploy\Exceptions\StageFailedException;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Tests\TestCase;
use Illuminate\Support\Facades\Event;
use RuntimeException;

final class DeploymentPipelineTest extends TestCase
{
    private function context(): DeploymentContext
    {
        $this->fixtureEnvironment();

        return $this->app->make(DeploymentManager::class)->createContext('testing', new DeploymentOptions);
    }

    private function stage(DeploymentStage $stage, \Closure $handler): PipelineStage
    {
        return new class($stage, $handler) implements PipelineStage
        {
            public function __construct(private DeploymentStage $stage, private \Closure $handler) {}

            public function stage(): DeploymentStage
            {
                return $this->stage;
            }

            public function handle(DeploymentContext $context): StageOutcome
            {
                return ($this->handler)($context);
            }
        };
    }

    public function test_records_each_stage_and_dispatches_events(): void
    {
        Event::fake([DeploymentStageStarted::class, DeploymentStageCompleted::class]);
        $context = $this->context();

        $this->app->make(DeploymentPipeline::class)->run($context, [
            $this->stage(DeploymentStage::BUILD, fn () => StageOutcome::passed('built')),
            $this->stage(DeploymentStage::MIGRATION, fn () => StageOutcome::skipped('disabled')),
            $this->stage(DeploymentStage::OPTIMIZATION, fn () => StageOutcome::warning('partial', ['careful'])),
        ]);

        $this->assertSame([StageStatus::PASSED, StageStatus::SKIPPED, StageStatus::WARNING], array_map(fn ($r) => $r->status, $context->stages));
        $this->assertSame(['careful'], $context->warnings);
        $this->assertGreaterThanOrEqual(0, $context->stages[0]->duration);
        Event::assertDispatchedTimes(DeploymentStageStarted::class, 3);
        Event::assertDispatchedTimes(DeploymentStageCompleted::class, 3);
    }

    public function test_a_failing_stage_stops_the_pipeline_with_a_redacted_message(): void
    {
        $context = $this->context();
        $this->app->make(SecretRedactor::class)->register('super-secret-value');
        $ran = false;

        try {
            $this->app->make(DeploymentPipeline::class)->run($context, [
                $this->stage(DeploymentStage::CONNECTION, fn () => throw new RuntimeException('auth failed for super-secret-value')),
                $this->stage(DeploymentStage::BUILD, function () use (&$ran) {
                    $ran = true;

                    return StageOutcome::passed();
                }),
            ]);
            $this->fail('The pipeline should fail.');
        } catch (StageFailedException $exception) {
            $this->assertSame(DeploymentStage::CONNECTION, $exception->stage);
            $this->assertSame('auth failed for ********', $exception->getMessage());
        }

        $this->assertFalse($ran);
        $this->assertSame(StageStatus::FAILED, $context->stages[0]->status);
        $this->assertSame('auth failed for ********', $context->stages[0]->message);
    }

    public function test_cancellation_stops_before_the_next_stage(): void
    {
        $context = $this->context();

        $this->expectException(DeploymentCancelledException::class);

        $this->app->make(DeploymentPipeline::class)->run($context, [
            $this->stage(DeploymentStage::BUILD, function (DeploymentContext $context) {
                $context->cancel();

                return StageOutcome::passed();
            }),
            $this->stage(DeploymentStage::TRANSFER, fn () => throw new RuntimeException('must not run')),
        ]);
    }
}
