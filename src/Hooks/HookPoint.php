<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Hooks;

enum HookPoint: string
{
    case BEFORE_DEPLOY = 'before_deploy';
    case BEFORE_BUILD = 'before_build';
    case AFTER_BUILD = 'after_build';
    case BEFORE_UPLOAD = 'before_upload';
    case AFTER_UPLOAD = 'after_upload';
    case BEFORE_MIGRATE = 'before_migrate';
    case AFTER_MIGRATE = 'after_migrate';
    case BEFORE_ACTIVATE = 'before_activate';
    case AFTER_ACTIVATE = 'after_activate';
    case AFTER_HEALTH_CHECK = 'after_health_check';
    case AFTER_DEPLOY = 'after_deploy';
    case ON_FAILURE = 'on_failure';
    case BEFORE_ROLLBACK = 'before_rollback';
    case AFTER_ROLLBACK = 'after_rollback';

    /**
     * Hooks that run before anything exists on the target only make sense locally by default.
     */
    public function defaultLocation(): string
    {
        return match ($this) {
            self::BEFORE_BUILD, self::AFTER_BUILD => 'local',
            default => 'remote',
        };
    }
}
