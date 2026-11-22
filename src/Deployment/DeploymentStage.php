<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

enum DeploymentStage: string
{
    case CONFIGURATION_VALIDATION = 'configuration_validation';
    case CONNECTION = 'connection';
    case PREFLIGHT = 'preflight';
    case LOCK = 'lock';
    case BUILD = 'build';
    case RELEASE_PREPARATION = 'release_preparation';
    case MAINTENANCE_MODE = 'maintenance_mode';
    case TRANSFER = 'transfer';
    case GIT_CHECKOUT = 'git_checkout';
    case SHARED_CONFIGURATION = 'shared_configuration';
    case DEPENDENCY_INSTALLATION = 'dependency_installation';
    case MIGRATION = 'migration';
    case OPTIMIZATION = 'optimization';
    case STORAGE_LINK = 'storage_link';
    case ACTIVATION = 'activation';
    case HEALTH_CHECK = 'health_check';
    case FINALIZATION = 'finalization';
    case PLAN = 'plan';

    public function label(): string
    {
        return match ($this) {
            self::CONFIGURATION_VALIDATION => 'Validating configuration',
            self::CONNECTION => 'Connecting to server',
            self::PREFLIGHT => 'Running preflight checks',
            self::LOCK => 'Acquiring deployment lock',
            self::BUILD => 'Building application',
            self::RELEASE_PREPARATION => 'Preparing release',
            self::MAINTENANCE_MODE => 'Enabling maintenance mode',
            self::TRANSFER => 'Uploading files',
            self::GIT_CHECKOUT => 'Checking out source',
            self::SHARED_CONFIGURATION => 'Linking shared files',
            self::DEPENDENCY_INSTALLATION => 'Installing dependencies',
            self::MIGRATION => 'Running migrations',
            self::OPTIMIZATION => 'Optimizing Laravel',
            self::STORAGE_LINK => 'Linking public storage',
            self::ACTIVATION => 'Activating release',
            self::HEALTH_CHECK => 'Running health checks',
            self::FINALIZATION => 'Finalizing deployment',
            self::PLAN => 'Planning transfer (dry run)',
        };
    }
}
