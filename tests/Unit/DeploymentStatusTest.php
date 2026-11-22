<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Deployment\DeploymentStatus;
use PHPUnit\Framework\TestCase;

class DeploymentStatusTest extends TestCase
{
    public function test_labels_name_the_operation(): void
    {
        $this->assertSame('Deployment successful', DeploymentStatus::SUCCEEDED->label());
        $this->assertSame('Rollback successful', DeploymentStatus::SUCCEEDED->label('rollback'));
        $this->assertSame('Rollback failed', DeploymentStatus::FAILED->label('rollback'));
        $this->assertSame('Cleanup completed with warnings', DeploymentStatus::COMPLETED_WITH_WARNINGS->label('cleanup'));
        $this->assertSame('Dry run completed', DeploymentStatus::DRY_RUN->label('rollback'));
    }
}
