# Architecture

This page describes how Desk Deploy is put together, how a deployment flows through it, and how to
extend it with your own drivers, strategies, checks and listeners. All classes live under the
`Atannex\DeskDeploy` namespace.

- [Overview](#overview)
- [Components](#components)
- [Service provider](#service-provider)
- [The deployment lifecycle](#the-deployment-lifecycle)
- [Contracts](#contracts)
- [Capability detection](#capability-detection)
- [Hooks](#hooks)
- [Events](#events)
- [Using the engine from PHP](#using-the-engine-from-php)
- [Adding a custom driver](#adding-a-custom-driver)
- [Adding a custom strategy](#adding-a-custom-strategy)
- [Custom preflight and health checks](#custom-preflight-and-health-checks)
- [Testing](#testing)

## Overview

```text
php artisan deploy production
  │
  ▼
Console\DeployCommand
  │
  ▼
Deployment\DeploymentManager ── creates DeploymentContext
  │                              (environment, options, strategy, logger)
  ▼
Deployment\DeploymentPipeline ── runs the strategy's stages in order
  │
  ├── Configuration   validation of the merged environment
  ├── Drivers         connection to the target, capability detection
  ├── Builders        build directory or verified artifact
  ├── Transfers       upload, synchronisation, public directory
  ├── Releases        release layout, activation, retention, rollback
  └── Health, Hooks   verification, user commands; events throughout
```

Two choices define a deployment and are independent of each other:

- the **driver** (`local`, `ssh`, `sftp`, `ftp`, `ftps`) decides how the target is reached;
- the **strategy** (`atomic`, `in_place`, `git`) decides how a build becomes the live application.

Git is a strategy, not a driver: `GitStrategy` runs `git` on the server through the connection of
an `ssh` (or `local`) driver, using `Drivers\Git\GitClient`.

Nothing is installed on the server. Every operation is either a file operation over the driver's
protocol or, where the target allows it, a command executed over SSH.

## Components

| Namespace | Responsibility |
| --- | --- |
| `Configuration` | `ConfigurationRepository` loads an environment and merges the global `build`, `transfer` and other inherited sections into it; `EnvironmentConfiguration` is the immutable, typed view used everywhere; `ConfigurationValidator` produces errors and warnings; `EnvironmentWriter` inserts environments into `config/desk-deploy.php` and writes non-secret values to `.env`. |
| `Deployment` | `DeploymentManager` (entry point), `DeploymentPipeline`, `DeploymentContext` (per-run state), `DeploymentLock`, `DeploymentLogger`, `RemoteArtisan`, results and status enums. |
| `Deployment\Stages` | One class per pipeline stage (`ConnectStage`, `TransferStage`, `ActivationStage`, ...). |
| `Strategies` | `StrategyManager` and the `atomic`, `in_place` and `git` strategies, which list their stages and implement rollback. |
| `Drivers` | `DriverManager` and the built-in drivers: `Local`, `Ssh` and `Sftp` (phpseclib), `Ftp` (libcurl, plain and TLS). `Git\GitClient` wraps remote `git` commands. |
| `Capabilities` | `CapabilityDetector` probes what a connected target can do and produces a `CapabilityReport`. |
| `Checks` | `PreflightManager` and the checks shared by the preflight stage and `deploy:doctor`. |
| `Builders` | `BuildManager` resolves the build mode and produces a build directory: `SourceCollector`, `ComposerBuilder`, `NodeBuilder`, `ArtifactBuilder`. |
| `Transfers` | `FileSynchronizer` (manifest-based synchronisation), `ArtifactUploader` (single-archive uploads), `PublicDirectoryPublisher` (`public_path`), `ExclusionMatcher` (gitignore-style patterns). |
| `Releases` | `ReleaseLayout` (paths on the target), `ReleaseRepository` (`.desk-deploy/releases.json`), `ReleaseManager` (create, link, activate, prune), `RollbackManager`. |
| `Hooks` | `HookManager` parses hook configuration, `HookExecutor` runs hooks locally or remotely. |
| `Health` | `HealthCheckRunner` with the `Files`, `Artisan` and `HTTP` checks. |
| `History` | `JsonHistoryRepository`, the default `DeploymentRepository`. |
| `Security` | `HostKeyVerifier`, `SecretRedactor`, `CommandValidator`, `PathValidator`, `ArtifactIntegrityVerifier`. See [Security](security.md). |
| `Process` | `ProcessRunner` (local processes), `RemoteCommand` (argument vectors and POSIX quoting), `ProcessResult`. |
| `Notifications` | `WebhookNotifier`. |
| `GitHub` | `WorkflowGenerator` for `deploy:init --github`. |
| `Console` | The `deploy:*` commands and `ConsoleObserver`, which renders live progress. |

## Service provider

`DeskDeployServiceProvider` extends `Spatie\LaravelPackageTools\PackageServiceProvider` and is
registered through package discovery.

- `configurePackage()` declares the package name (`desk-deploy`), the configuration file
  (`config/desk-deploy.php`, publish tag `desk-deploy-config`) and the twelve console commands.
- `packageRegistered()` registers the container bindings: singletons for `SecretRedactor` (one
  redactor per process, so every component masks the same secrets), `StrategyManager`,
  `DeploymentManager` (also aliased as `desk-deploy`), `DeploymentRepository` (bound to
  `JsonHistoryRepository`) and `DriverManager`, whose factory registers the five built-in drivers.
- `packageBooted()` registers the `WebhookNotifier` listener for `DeploymentCompleted` and
  `DeploymentFailed` and, in the console, the `desk-deploy-workflows` publish tag for the raw GitHub
  Actions templates.

The `DeskDeploy` facade resolves `DeploymentManager`.

Because `DriverManager`, `StrategyManager` and `DeploymentRepository` are singletons, extensions
registered on them in your own service provider's `boot()` method are seen by every command.

## The deployment lifecycle

### deploy

`DeploymentManager::deploy()`:

1. Loads the environment (registering its credentials with the redactor), creates the local storage
   directory, applies `--strategy` and `--build` overrides, and creates a `DeploymentContext` with a
   ULID deployment id.
2. Dispatches `DeploymentStarted`.
3. Asks the strategy for its stages (`DeploymentStrategy::stages()`), or uses the dry-run stages
   (configuration validation, connection, preflight, plan).
4. Runs the stages through `DeploymentPipeline`.
5. On failure: if an atomic release was already activated (a failed health check, an aborting
   `after_activate` / `after_health_check` / `after_deploy` hook or a later stage error), the previous
   release is restored automatically when `rollback.automatic` is on (outcome `rolled_back`). Atomic
   releases that were never activated are removed, a `pending` release is marked `failed`,
   maintenance mode is lifted when that is safe (atomic) and `on_failure` hooks run.
6. Always: releases the locks, deletes temporary local paths (build workspaces, transfer archives)
   and disconnects.
7. Except for dry runs: records the result in the history and dispatches `DeploymentCompleted` or
   `DeploymentFailed`.

The stage order of each strategy is documented in
[Deployment strategies](deployment-strategies.md#stage-order-per-strategy).

### Other operations

| Operation | Stages |
| --- | --- |
| `rollback()` | Configuration validation, Connection, Lock, Rollback (reported as *Activation*), Health check |
| `cleanup()` | Configuration validation, Connection, Lock, Cleanup (reported as *Finalization*) |
| `status()` | Connection only, outside the pipeline, with capability probes that do not write |

### Pipeline semantics

For each stage the pipeline:

1. stops with `DeploymentCancelledException` if the run was cancelled (SIGINT/SIGTERM);
2. notifies the observer and dispatches `DeploymentStageStarted`;
3. calls `PipelineStage::handle()`, which either returns a `StageOutcome` (`passed`, `skipped` or
   `warning` with a list of warnings) or throws;
4. records a redacted `StageResult` (with its duration), notifies the observer and dispatches
   `DeploymentStageCompleted`, including for a failed stage;
5. on an exception, rethrows it wrapped in `StageFailedException`, which carries the failed
   `DeploymentStage`. The first failure ends the run.

`DeploymentContext` carries all per-run state: the environment, options, strategy, logger, the
connection, the capability report, the release being deployed, the previous release id, the build,
the transfer plan, flags (`activated`, `maintenanceEnabled`, `lockAcquired`), warnings, skipped
operations and a free-form `metadata` array. Stages communicate only through the context.

`DeploymentContext::skip($operation, $reason, $manualAction)` records an operation that is configured
but cannot run on the target (for example migrations over FTP); `warn()` records a warning. Either
makes the final status `completed_with_warnings`.

## Contracts

All in `Atannex\DeskDeploy\Contracts`:

| Interface | Implemented by | Purpose |
| --- | --- | --- |
| `DeploymentDriver` | `LocalDriver`, `SshDriver`, `SftpDriver`, `FtpDriver` | Validates driver-specific configuration and creates unconnected connections. |
| `ConnectionInterface` | `LocalConnection`, `PhpseclibConnection`, `FtpConnection` | A live connection: `connect()`, `disconnect()`, `isConnected()`, `describe()`, plus `TransferDriver` and `CommandExecutor`. |
| `TransferDriver` | (connections) | Filesystem operations: `exists`, `isDirectory`, `isLink`, `makeDirectory`, `put`, `upload`, `read`, `delete`, `deleteDirectory`, `listDirectory`, `rename`, permissions, symbolic links, `freeSpace`. Every method throws on failure. |
| `CommandExecutor` | (connections) | `canExecute()` and `execute(RemoteCommand, ?int $timeout)`, which returns a `ProcessResult` without throwing on a non-zero exit code. |
| `DeploymentStrategy` | `AtomicStrategy`, `InPlaceStrategy`, `GitStrategy` | Required capabilities, validation, the ordered stages, rollback support. |
| `PipelineStage` | `Deployment\Stages\*` | One step: `stage()` returns its `DeploymentStage`, `handle()` performs it. |
| `PreflightCheck` | `Checks\*Check` | A diagnostic returning a `CheckResult` (`pass`, `warn`, `fail`, with an optional hint) or `null` when it does not apply. |
| `HealthCheckInterface` | `Health\*HealthCheck` | A post-activation check: `applies()` and `check()`. |
| `BuildInterface` | `ComposerBuilder`, `NodeBuilder` | A build step inside a build workspace. |
| `DeploymentRepository` | `JsonHistoryRepository` | Deployment history: `record()`, `forEnvironment()`, `latest()`. |
| `DeploymentObserver` | `Console\ConsoleObserver` | Live progress: stage start/finish, messages, progress, yes/no confirmation. |

## Capability detection

After connecting, `ConnectStage` runs `CapabilityDetector`, which probes the target instead of
trusting the driver name:

| Capability | How it is determined |
| --- | --- |
| `file_transfer` | Always available. |
| `remote_execution` | `ConnectionInterface::canExecute()`. SSH: always (unless the driver forbids it); SFTP: runs `echo desk-deploy-ok`; FTP: never; local: unless `connection.execute = false`. |
| `symlinks` | The protocol must support links; then a link is created and removed in `<path>/.desk-deploy/`. Not probed during dry runs or `deploy:status` (reported as unknown). |
| `file_permissions` | `TransferDriver::supportsPermissions()`. |
| `artisan`, `composer`, `git`, `node`, `archive_extraction` | With remote execution only: `<php> -r 'echo PHP_VERSION;'`, `<composer> --version`, `git --version`, `node --version`, `unzip -v`. |
| `maintenance_mode` | Same as `artisan`. |
| `storage_link`, `atomic_releases` | Same as `symlinks`. |
| `health_check` | `health_check.url` is set and health checks are enabled. |

Results can be forced with the environment's `capabilities` key, for example
`'capabilities' => ['composer' => false]` to never run Composer on the server, or `['symlinks' => true]`
if the probe cannot run.

Capabilities are used in three places: the `Capabilities` preflight check fails when the strategy's
`requiredCapabilities()` (plus Composer and remote execution for build mode `remote`) are missing;
stages skip optional operations with a manual action when a capability is missing; and
`deploy:doctor` and `deploy:status` display the report.

## Hooks

Hooks are configured per environment (see [Configuration](configuration.md#hooks)). Local hooks
always run in the project directory (`base_path()`). Remote hooks need remote execution; on targets
without it they are skipped and reported as manual actions.

| Hook | Runs in stage | Remote working directory |
| --- | --- | --- |
| `before_deploy` | Lock, right after the locks are acquired | `path` |
| `before_build`, `after_build` | Build, around the build (local by default; not run by the Git strategy, which has no build stage) | `path` |
| `before_upload` | Transfer or Git checkout, before files change | atomic: the new, still empty release directory; otherwise `path` |
| `after_upload` | Transfer or Git checkout, after files changed | application directory |
| `before_migrate`, `after_migrate` | Migration, only when migrations actually run | application directory |
| `before_activate`, `after_activate` | Activation, around the `current` switch and lifting maintenance mode | application directory |
| `after_health_check` | Health check, only when all checks passed | application directory |
| `after_deploy` | Finalization, after the release is recorded and before old releases are pruned | application directory |
| `on_failure` | After a failed deployment (not dry runs) or a failed manual rollback, while still connected; after any automatic rollback | `path` |
| `before_rollback` | Manual or automatic rollback, before anything changes (before maintenance mode) | the live application (`current` or `path`) |
| `after_rollback` | Manual or automatic rollback, after the restored release is active (after maintenance mode is lifted) | the live (restored) application (`current` or `path`) |

*Application directory* means the new release directory (`releases/<id>`) for atomic deployments and
`path` for the others.

Points to be aware of:

- The Lock stage is also part of `deploy:rollback` and `deploy:cleanup`, but it runs `before_deploy`
  hooks only for deployments.
- Automatic rollbacks run `before_rollback` / `after_rollback` too, but a failing rollback hook never
  stops the restore there: it is recorded as a warning. In a manual rollback an aborting
  `before_rollback` hook stops the rollback before anything changed; an aborting `after_rollback`
  hook fails the rollback although the release was already restored.
- A hook with `on_failure => 'abort'` that fails after activation (`after_activate`,
  `after_health_check`, `after_deploy`) fails the deployment and, for atomic deployments, triggers the
  same automatic rollback as a failed health check (`rollback.automatic`, outcome `rolled_back`).
  In-place and Git deployments cannot be restored automatically: the new code stays live and a
  warning says so (Git: run `deploy:rollback`; in-place: redeploy). Old releases are pruned only after
  `after_deploy` succeeded, so the previous release still exists.
- A failing `on_failure` hook is recorded as a warning and never masks the original error.
- Hook failure messages (and all warnings in a result) are redacted before they are stored.

Every hook receives these environment variables (empty values are omitted):

| Variable | Value |
| --- | --- |
| `DESK_DEPLOY_ID` | Deployment id (ULID) |
| `DESK_DEPLOY_ENVIRONMENT` | Environment name |
| `DESK_DEPLOY_STRATEGY` | Strategy name |
| `DESK_DEPLOY_PATH` | `path` |
| `DESK_DEPLOY_RELEASE` | Release id being deployed or restored |
| `DESK_DEPLOY_PREVIOUS_RELEASE` | Release that was active before |
| `DESK_DEPLOY_COMMIT` | Commit, when known |
| `DESK_DEPLOY_ROLLBACK_FROM` | Rollbacks only: the release being left (the failed one for automatic rollbacks) |
| `DESK_DEPLOY_ROLLBACK_TO` | Rollbacks only: the release being restored |
| `DESK_DEPLOY_ROLLBACK_AUTOMATIC` | Rollbacks only: `1` for an automatic rollback, `0` for `deploy:rollback` |

During an automatic rollback `DESK_DEPLOY_RELEASE` is still the failed release; use
`DESK_DEPLOY_ROLLBACK_TO` for the release being restored.

## Events

All events live in `Atannex\DeskDeploy\Events` and are dispatched through Laravel's event dispatcher.
Payloads are public readonly properties.

| Event | Dispatched | Properties |
| --- | --- | --- |
| `DeploymentStarted` | At the start of `deploy`, including dry runs | `deploymentId`, `environment`, `driver`, `strategy`, `dryRun` |
| `DeploymentStageStarted` | Before every stage of a deployment, dry run, rollback or cleanup | `deploymentId`, `environment`, `stage` (`Deployment\DeploymentStage`) |
| `DeploymentStageCompleted` | After every stage, also when it failed | `deploymentId`, `environment`, `result` (`Deployment\StageResult`: `stage`, `status`, `duration`, `message`, `warnings`) |
| `DeploymentCompleted` | After a deployment or manual rollback with status `succeeded` or `completed_with_warnings` (not dry runs) | `result` (`Deployment\DeploymentResult`; `type` is `deploy` or `rollback`) |
| `DeploymentFailed` | After a deployment with status `failed`, `rolled_back` or `cancelled`, or a failed manual rollback (not dry runs) | `result` |
| `RollbackStarted` | Before a manual or automatic rollback | `environment`, `fromRelease`, `toRelease`, `automatic` |
| `DeploymentRolledBack` | After a manual or automatic rollback | `environment`, `fromRelease`, `toRelease`, `automatic` |
| `CleanupCompleted` | At the end of `deploy:cleanup` | `environment`, `removedReleases` (list of ids), `removedArtifacts` (count of local files) |

For automatic rollbacks, `fromRelease` is the release that failed (health check or an aborting hook
after activation); for manual rollbacks it is the release that was active. `DeploymentCompleted` and
`DeploymentFailed` are dispatched after the locks have been released, the connection closed and the
history written. Manual rollbacks dispatch them too, with `$event->result->type === 'rollback'`;
check `type` if a listener should only react to deployments.

`DeploymentResult` exposes `id`, `type` (`deploy`, `rollback`, `cleanup`), `environment`, `driver`,
`strategy`, `buildMode`, `status` (`Deployment\DeploymentStatus`), `startedAt`, `finishedAt`,
`releaseId`, `previousReleaseId`, `commit`, `stages`, `warnings`, `skipped`, `error` (redacted),
`rolledBackTo`, `capabilities`, `plan`, and the methods `successful()` and `duration()`.

Listening, for example in `AppServiceProvider::boot()`:

```php
use Atannex\DeskDeploy\Events\DeploymentCompleted;
use Atannex\DeskDeploy\Events\DeploymentFailed;
use Atannex\DeskDeploy\Events\DeploymentRolledBack;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

Event::listen(function (DeploymentCompleted $event): void {
    if ($event->result->type !== 'deploy') {
        return; // a manual rollback
    }

    Log::channel('audit')->info('Deployed', [
        'environment' => $event->result->environment,
        'release' => $event->result->releaseId,
        'commit' => $event->result->commit,
        'duration' => round($event->result->duration(), 1),
    ]);
});

Event::listen(function (DeploymentFailed $event): void {
    Log::channel('audit')->error('Deployment '.$event->result->status->value, [
        'environment' => $event->result->environment,
        'error' => $event->result->error,
    ]);
});

Event::listen(function (DeploymentRolledBack $event): void {
    Log::channel('audit')->warning(sprintf(
        '%s rolled back from %s to %s (%s)',
        $event->environment,
        $event->fromRelease ?? 'none',
        $event->toRelease,
        $event->automatic ? 'automatic' : 'manual',
    ));
});
```

Listeners run synchronously inside the deploy command. Keep them fast and do not let them throw: an
exception thrown by a `DeploymentCompleted` listener surfaces after the deployment has already
finished. Queue heavy work (`ShouldQueue` listeners) if your queue is available on the deploying
machine.

The built-in webhook (`notifications.webhook_url`) is itself a listener on `DeploymentCompleted` and
`DeploymentFailed`; see [Configuration](configuration.md#notifications). It maps a result to a
`notifications.events` name: `completed`, `failed` or `rolled_back` (an automatic rollback, or a
successful manual rollback). A failed manual rollback is `failed`. The payload includes
`deployment.type`.

## Using the engine from PHP

The commands are thin wrappers around `DeploymentManager`, available through the `DeskDeploy` facade:

```php
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Facade\DeskDeploy;

$result = DeskDeploy::deploy('staging', new DeploymentOptions(
    force: true,
    buildMode: 'ci',
    skipMigrations: false,
));

if (! $result->successful()) {
    report(new RuntimeException($result->error ?? 'Deployment failed'));
}

$status = DeskDeploy::status('production');        // EnvironmentStatus
$rollback = DeskDeploy::rollback('production');    // previous successful release
```

`DeploymentOptions` accepts `dryRun`, `force`, `buildMode`, `strategy`, `branch`, `commit`,
`artifact`, `skipBuild`, `skipMigrations`, `skipHealthCheck` and `interactive` (default `false`, so
confirmations configured with `migrations.require_confirmation` need `force: true`). Pass a
`DeploymentObserver` as the third argument of `deploy()` to receive live progress.

To store history somewhere else, bind your own `Contracts\DeploymentRepository` implementation in a
service provider; it replaces `JsonHistoryRepository` for recording and for `deploy:history`.

## Adding a custom driver

A driver is a factory for connections. Implement `Contracts\DeploymentDriver` and a connection that
implements `Contracts\ConnectionInterface`, then register the driver with `DriverManager::extend()`.

```php
namespace App\Deployment;

use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Contracts\ConnectionInterface;
use Atannex\DeskDeploy\Contracts\DeploymentDriver;
use Atannex\DeskDeploy\Security\SecretRedactor;

final class WebDavDriver implements DeploymentDriver
{
    public function __construct(private readonly SecretRedactor $redactor) {}

    public function name(): string
    {
        return 'webdav';
    }

    public function validate(EnvironmentConfiguration $environment): array
    {
        $errors = [];

        foreach (['host', 'username', 'password'] as $key) {
            if ($environment->string('connection.'.$key) === null) {
                $errors[] = sprintf('connection.%s is required for WebDAV.', $key);
            }
        }

        return $errors;
    }

    public function createConnection(EnvironmentConfiguration $environment): ConnectionInterface
    {
        // Return an unconnected connection; ConnectStage calls connect().
        return new WebDavConnection($environment->array('connection'), $this->redactor);
    }

    public function requiresRemoteExecution(): bool
    {
        return false;
    }
}
```

Register it in a service provider:

```php
use App\Deployment\WebDavDriver;
use Atannex\DeskDeploy\Drivers\DriverManager;
use Illuminate\Contracts\Container\Container;

public function boot(): void
{
    $this->app->make(DriverManager::class)->extend(
        'webdav',
        static fn (Container $app) => $app->make(WebDavDriver::class),
    );
}
```

The factory receives the container and is called once; the driver instance is then cached.
Registering a name that already exists replaces that driver. The environment then uses
`'driver' => 'webdav'`, and `deploy:validate` accepts the name and runs your `validate()`.

What the connection must guarantee:

- **Fail loudly.** Every `TransferDriver` method throws on failure (a `TransferException` or another
  `DeploymentException`); nothing may fail silently. `makeDirectory()` creates parents and succeeds
  if the directory exists; `rename()` replaces the destination where the protocol allows it.
- **Connection errors** from `connect()` should be `ConnectionException`s: only those are retried
  (`connection.retries`). Throw `HostKeyVerificationException` for server identity failures; they are
  never retried.
- **Command execution.** If the target cannot run commands, return `false` from `canExecute()` and
  throw `CapabilityUnavailableException` from `execute()`. If it can, honour the working directory,
  environment and timeout of the `RemoteCommand`, return a `ProcessResult` and do not throw on a
  non-zero exit code.
- **Symbolic links.** Return `false` from `supportsSymlinks()` when the protocol has none; atomic and
  Git deployments will then be refused by the `Capabilities` check. `replaceSymlink()` returns
  `false` when the replacement could not be atomic.
- **Unknown values.** Return `null` from `freeSpace()` when it cannot be determined, and `false` from
  `supportsPermissions()` when `chmod()` is not reliable.
- **No credentials in output.** `describe()` returns a credential-free string such as
  `webdav://deploy@dav.example.com`. Pass exception messages through the injected `SecretRedactor`,
  and `register()` any secret your connection derives at runtime (tokens, decrypted keys). Values
  under sensitive configuration keys are registered automatically.

Limitations of custom drivers:

- Validation rules tied to driver names (FTP-specific errors and warnings, host key warnings) do not
  apply to them. Put equivalent rules in `validate()`.
- `deploy:init` only offers the built-in drivers, and the GitHub workflow generator falls back to the
  `ssh` secret list for an unknown driver.
- `deploy:trust` only works with `ssh` and `sftp`.
- `requiresRemoteExecution()` is informational; capability detection relies on `canExecute()`.

Extending `SshDriver` (as `SftpDriver` does) is the simplest way to build an SSH variant; its
`SftpClientFactory` can be rebound to customise how phpseclib clients are created.

## Adding a custom strategy

A strategy returns the list of stages and implements rollback. Extend `Strategies\AbstractStrategy`,
which provides `make()` to resolve stage classes from the container and an empty `validate()`:

```php
namespace App\Deployment;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\Stages;
use Atannex\DeskDeploy\Exceptions\RollbackException;
use Atannex\DeskDeploy\Releases\Release;
use Atannex\DeskDeploy\Strategies\AbstractStrategy;

/**
 * In-place deployment without migrations, maintenance mode or optimisation,
 * for a static marketing site built with Laravel.
 */
final class StaticSiteStrategy extends AbstractStrategy
{
    public function name(): string
    {
        return 'static_site';
    }

    public function requiredCapabilities(EnvironmentConfiguration $environment): array
    {
        return [DeploymentCapability::FILE_TRANSFER];
    }

    public function stages(DeploymentContext $context): array
    {
        return $this->make([
            Stages\ValidateConfigurationStage::class,
            Stages\ConnectStage::class,
            Stages\PreflightStage::class,
            Stages\LockStage::class,
            Stages\BuildStage::class,
            Stages\PrepareReleaseStage::class,
            Stages\TransferStage::class,
            Stages\ActivationStage::class,
            Stages\HealthCheckStage::class,
            Stages\FinalizeStage::class,
        ]);
    }

    public function supportsRollback(): bool
    {
        return false;
    }

    public function rollback(DeploymentContext $context, Release $target): void
    {
        throw new RollbackException('Static site deployments cannot be rolled back; redeploy instead.');
    }
}
```

Register it with a class name or a factory closure:

```php
use App\Deployment\StaticSiteStrategy;
use Atannex\DeskDeploy\Strategies\StrategyManager;

public function boot(): void
{
    $this->app->make(StrategyManager::class)->extend('static_site', StaticSiteStrategy::class);
}
```

Unlike drivers, strategies are resolved again for every operation. The environment then uses
`'strategy' => 'static_site'`, and `--strategy=static_site` works on the command line.

What to know before writing one:

- **The built-in stages special-case the built-in strategy names.** Release directories, the
  `current` symlink, shared links, retention, failure cleanup and automatic rollback only happen
  when the strategy is named `atomic`. `public_path` (and its `storage` link) and the in-place parts
  of the dry-run plan only apply to `in_place`; the `Git repository` check and remote dependency
  installation without a remote build only to `git`. Any other name is handled like an in-place
  deployment into `path`: the application directory is `path`, files are synchronised with the
  manifest (honouring `transfer.protected`), and failures are not rolled back.
- **Stage labels come from the `DeploymentStage` enum**, which is fixed. A custom `PipelineStage`
  must return one of the existing cases from `stage()`; choose the one that best describes it.
- Custom stages implement `Contracts\PipelineStage`. Return `StageOutcome::passed()`, `skipped()` or
  `warning()`; throw to fail. Use `$context->skip()` for configured operations the target cannot
  perform and `$context->warn()` for warnings. Use `Deployment\RemoteArtisan` to run Artisan and
  Composer remotely; it validates arguments and uses the environment's binaries.
- `validate()` errors appear in `deploy:validate` and the first stage. `requiredCapabilities()` is
  enforced by the `Capabilities` preflight check.
- `rollback()` is called by `RollbackManager` after the `before_rollback` hooks (and the optional
  database rollback); the manager records the target as active afterwards.

## Custom preflight and health checks

`PreflightManager` and `HealthCheckRunner` are container singletons, so checks added with `add()`
in a service provider's `boot()` apply to every later operation:

```php
use App\Deployment\QueueWorkersStoppedCheck;
use App\Deployment\HorizonHealthCheck;
use Atannex\DeskDeploy\Checks\PreflightManager;
use Atannex\DeskDeploy\Health\HealthCheckRunner;

public function boot(): void
{
    $this->app->make(PreflightManager::class)->add(QueueWorkersStoppedCheck::class);  // class-string of a PreflightCheck
    $this->app->make(HealthCheckRunner::class)->add($this->app->make(HorizonHealthCheck::class)); // HealthCheckInterface instance
}
```

- A `PreflightCheck` receives a `Checks\DiagnosticContext` (environment, strategy, build mode,
  connection, capability report, connection error, whether writes are allowed). Return `null` when
  the check does not apply, for example when `$context->connected()` is `false`. A thrown exception
  is reported as a failed check. Preflight checks also run in `deploy:doctor`.
- A `HealthCheckInterface` receives the `DeploymentContext`. Health checks run in order and stop at
  the first failure; a failure triggers the automatic rollback of atomic deployments.

## Testing

The package's own suite uses PHPUnit and Orchestra Testbench:

```bash
composer test                       # vendor/bin/phpunit
composer analyse                    # PHPStan
composer format                     # Laravel Pint
vendor/bin/phpunit --testsuite=Unit
```

| Suite | Contents |
| --- | --- |
| `Unit` | Security components (redactor, host key verifier, path and command validators, artifact verifier), exclusion matching, synchronisation planning, locks and releases, pipeline, hooks and health checks, configuration, workflows and notifications. |
| `Feature` | The Artisan commands. |
| `Integration` | End-to-end deployments with the `local` driver (atomic, in-place, build and Git), and the SSH/SFTP and FTP/FTPS drivers against real servers. |

The SSH/SFTP and FTP/FTPS integration tests are opt-in. They start small Python servers from
`tests/Fixtures/servers/` (`ssh_server.py`, `ftp_server.py`) through `tests/Fixtures/TestServer.php`
on a free local port. Point `DESK_DEPLOY_TEST_PYTHON` at an interpreter that has the required
modules:

```bash
python3 -m venv /tmp/desk-deploy-venv
/tmp/desk-deploy-venv/bin/pip install asyncssh pyftpdlib pyopenssl
DESK_DEPLOY_TEST_PYTHON=/tmp/desk-deploy-venv/bin/python vendor/bin/phpunit --testsuite=Integration
```

Without it, those tests are skipped with a message naming the missing modules (`asyncssh` for SSH,
`pyftpdlib` and `pyopenssl` for FTP). Tests that need `unzip` are skipped when it is not installed.

### Testing your own integration

- Use the `local` driver against a temporary directory outside your project for end-to-end tests of
  your configuration, hooks, listeners and custom strategies. It exercises the same pipeline,
  release layout and commands as a server deployment; set `connection.execute = false` to simulate a
  transfer-only host.
- Use `Event::fake([DeploymentCompleted::class, ...])` to assert on events without running
  listeners.
- Implement `DeploymentObserver` to capture stage progress in tests.
- To test code that talks to SSH without a network, rebind `Drivers\Ssh\SftpClientFactory`, which
  exists so the phpseclib client can be substituted.
