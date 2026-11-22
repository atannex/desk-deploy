<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Facade;

use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Illuminate\Support\Facades\Facade;

/**
 * @method static \Atannex\DeskDeploy\Deployment\DeploymentResult deploy(?string $environment = null, ?\Atannex\DeskDeploy\Deployment\DeploymentOptions $options = null, ?\Atannex\DeskDeploy\Contracts\DeploymentObserver $observer = null, ?\Atannex\DeskDeploy\Deployment\DeploymentContext &$context = null)
 * @method static \Atannex\DeskDeploy\Deployment\DeploymentResult rollback(?string $environment = null, ?string $release = null, ?\Atannex\DeskDeploy\Deployment\DeploymentOptions $options = null, bool $includeDatabase = false, ?\Atannex\DeskDeploy\Contracts\DeploymentObserver $observer = null)
 * @method static \Atannex\DeskDeploy\Deployment\DeploymentResult cleanup(?string $environment = null, int $artifactMaxAge = 86400, ?\Atannex\DeskDeploy\Deployment\DeploymentOptions $options = null, ?\Atannex\DeskDeploy\Contracts\DeploymentObserver $observer = null)
 * @method static \Atannex\DeskDeploy\Deployment\EnvironmentStatus status(?string $environment = null)
 * @method static \Atannex\DeskDeploy\Configuration\EnvironmentConfiguration environment(?string $name = null)
 * @method static \Atannex\DeskDeploy\Deployment\DeploymentContext createContext(?string $environment, \Atannex\DeskDeploy\Deployment\DeploymentOptions $options, ?\Atannex\DeskDeploy\Contracts\DeploymentObserver $observer = null)
 *
 * Note: the by-reference $context of deploy() is not filled when called
 * through the facade (static proxies pass arguments by value); resolve
 * DeploymentManager from the container when you need it.
 *
 * @see DeploymentManager
 */
class DeskDeploy extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return DeploymentManager::class;
    }
}
