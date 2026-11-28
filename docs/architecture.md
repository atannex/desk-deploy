# Architecture

Desk Deploy is built around a deployment pipeline that separates server connections, deployment strategies, build processes, file transfers, and deployment lifecycle operations.

All package classes use the `Atannex\DeskDeploy` namespace.

## Overview

A deployment starts with an Artisan command and is handled by the `DeploymentManager`. The manager creates a deployment context and passes it to the pipeline, which executes the stages defined by the selected strategy.

```text
Artisan Command
      │
      ▼
DeploymentManager
      │
      ▼
DeploymentPipeline
      │
      ├── Configuration
      ├── Connection & Capabilities
      ├── Preflight Checks
      ├── Build
      ├── Transfer
      ├── Migration & Optimization
      ├── Activation
      ├── Health Checks
      └── Finalization
```

Two independent settings determine how a deployment works:

- **Driver:** How Desk Deploy connects to the target.
- **Strategy:** How the application is deployed.

For example, SSH can be used with atomic deployments or Git deployments.

## Core components

| Component | Responsibility |

|---|---|
| Configuration | Loads, merges, and validates deployment settings. |
| Deployment | Manages the deployment lifecycle and pipeline. |
| Drivers | Connects to local or remote environments. |
| Strategies | Defines deployment stages and rollback behavior. |
| Builders | Prepares application files and build artifacts. |
| Transfers | Uploads and synchronizes files. |
| Releases | Manages releases, activation, retention, and rollback. |
| Capabilities | Detects available server functionality. |
| Checks | Runs deployment preflight checks. |
| Health | Verifies the application after deployment. |
| Hooks | Executes custom commands during deployment. |
| History | Records deployment results. |
| Security | Handles credentials, host verification, paths, and artifacts. |
| Notifications | Sends deployment notifications. |

## Service provider

`DeskDeployServiceProvider` registers the package's configuration, Artisan commands, and core services with Laravel's service container.

The package is registered through Laravel package discovery. The `DeskDeploy` facade provides access to the deployment manager.

Drivers, strategies, checks, and other extensions can be registered through their respective managers.

## Deployment lifecycle

`DeploymentManager` is the main entry point for deployments, rollbacks, cleanup, and status checks.

A deployment generally follows these steps:

1. Load and validate the environment configuration.
2. Connect to the target and detect its capabilities.
3. Run preflight checks.
4. Acquire deployment locks.
5. Build the application or prepare an artifact.
6. Transfer files to the target.
7. Run migrations and optimization when supported.
8. Activate the release.
9. Run health checks.
10. Record the result and clean up temporary files.

Each step is handled by a dedicated pipeline stage.

If a stage fails, the pipeline stops. Atomic deployments can automatically restore the previous release when configured. Operations that cannot run on the target are reported as warnings and manual actions.

## Drivers and strategies

### Drivers

Drivers handle connections and file operations.

Built-in drivers:

- `local`
- `ssh`
- `sftp`
- `ftp`
- `ftps`

Drivers implement the `DeploymentDriver` contract and provide a connection implementing `ConnectionInterface`.

### Strategies

Strategies determine the deployment process.

- `atomic` — creates releases and switches the active release after deployment.
- `in_place` — synchronizes files directly into the application directory.
- `git` — fetches and checks out the requested commit on the server.

Strategies implement the `DeploymentStrategy` contract and define their required capabilities, stages, and rollback behavior.

## Capability detection

Desk Deploy checks what the target supports instead of assuming every server has the same tools.

Capabilities include:

- Remote command execution
- Symlinks
- PHP and Artisan
- Composer
- Git
- Node.js
- Archive extraction
- File permissions
- Maintenance mode

Capabilities determine which operations can run and which must be skipped or completed manually.

## Hooks

Hooks allow you to run custom commands at specific points during deployment.

Available hooks include:

```text
before_deploy
before_build
after_build
before_upload
after_upload
before_migrate
after_migrate
before_activate
after_activate
after_health_check
after_deploy
on_failure
before_rollback
after_rollback
```

Hooks can run locally or remotely, depending on the target's capabilities.

```php
'hooks' => [
    'before_migrate' => [
        'php artisan backup:run --only-db',
    ],

    'after_activate' => [
        'php artisan queue:restart',
    ],
],
```

Hooks execute commands with the permissions of the configured account. Only use commands you trust.

## Events

Desk Deploy dispatches Laravel events throughout the deployment lifecycle.

| Event | Description |

|---|---|
| `DeploymentStarted` | Deployment begins. |
| `DeploymentStageStarted` | A stage begins. |
| `DeploymentStageCompleted` | A stage finishes. |
| `DeploymentCompleted` | Deployment or rollback completes successfully. |
| `DeploymentFailed` | Deployment or rollback fails. |
| `RollbackStarted` | Rollback begins. |
| `DeploymentRolledBack` | A release has been restored. |
| `CleanupCompleted` | Cleanup finishes. |

These events can be used for logging, monitoring, notifications, and other integrations.

## Using Desk Deploy from PHP

You can use the deployment engine directly without running an Artisan command.

```php
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Facade\DeskDeploy;

$result = DeskDeploy::deploy('production', new DeploymentOptions(
    force: true,
    buildMode: 'ci',
));

if (! $result->successful()) {
    report(new RuntimeException(
        $result->error ?? 'Deployment failed.'
    ));
}
```

Other available operations include:

```php
DeskDeploy::status('production');

DeskDeploy::rollback('production');

DeskDeploy::cleanup('production');
```

The deployment result contains the status, release information, stages, warnings, errors, and other deployment details.

## Extending Desk Deploy

Desk Deploy supports custom drivers, strategies, preflight checks, health checks, and deployment observers.

Extensions can be registered through their respective managers in a service provider.

### Custom drivers

Implement:

- `Contracts\DeploymentDriver`
- `Contracts\ConnectionInterface`

Register the driver through `DriverManager::extend()`.

### Custom strategies

Implement `Contracts\DeploymentStrategy` or extend `Strategies\AbstractStrategy`.

Register the strategy through `StrategyManager::extend()`.

### Custom checks

Implement `Contracts\PreflightCheck` or `Contracts\HealthCheckInterface` and register them with the corresponding manager.

See the extension documentation for implementation details and examples.

## Testing

Desk Deploy uses PHPUnit and Orchestra Testbench.

```bash
composer test
composer analyse
composer format
```

The test suite includes unit, feature, and integration tests. Integration tests can run against local deployment targets and optional SSH/SFTP and FTP/FTPS test servers.

See [Contributing](../CONTRIBUTING.md) for testing requirements.
