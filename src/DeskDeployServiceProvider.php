<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy;

use Atannex\DeskDeploy\Checks\PreflightManager;
use Atannex\DeskDeploy\Console\BuildCommand;
use Atannex\DeskDeploy\Console\CleanupCommand;
use Atannex\DeskDeploy\Console\DeployCommand;
use Atannex\DeskDeploy\Console\DoctorCommand;
use Atannex\DeskDeploy\Console\HistoryCommand;
use Atannex\DeskDeploy\Console\InitCommand;
use Atannex\DeskDeploy\Console\InstallCommand;
use Atannex\DeskDeploy\Console\RollbackCommand;
use Atannex\DeskDeploy\Console\ServersCommand;
use Atannex\DeskDeploy\Console\StatusCommand;
use Atannex\DeskDeploy\Console\TrustCommand;
use Atannex\DeskDeploy\Console\ValidateCommand;
use Atannex\DeskDeploy\Contracts\DeploymentRepository;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Drivers\DriverManager;
use Atannex\DeskDeploy\Drivers\Ftp\FtpDriver;
use Atannex\DeskDeploy\Drivers\Local\LocalDriver;
use Atannex\DeskDeploy\Drivers\Sftp\SftpDriver;
use Atannex\DeskDeploy\Drivers\Ssh\SshDriver;
use Atannex\DeskDeploy\Events\DeploymentCompleted;
use Atannex\DeskDeploy\Events\DeploymentFailed;
use Atannex\DeskDeploy\Health\HealthCheckRunner;
use Atannex\DeskDeploy\History\JsonHistoryRepository;
use Atannex\DeskDeploy\Notifications\WebhookNotifier;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Strategies\StrategyManager;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;

class DeskDeployServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package
            ->name('desk-deploy')
            ->hasConfigFile()
            ->hasConsoleCommands([
                InstallCommand::class,
                InitCommand::class,
                DeployCommand::class,
                BuildCommand::class,
                RollbackCommand::class,
                StatusCommand::class,
                HistoryCommand::class,
                DoctorCommand::class,
                ValidateCommand::class,
                ServersCommand::class,
                CleanupCommand::class,
                TrustCommand::class,
            ]);
    }

    public function packageRegistered(): void
    {
        $this->app->singleton(SecretRedactor::class);
        $this->app->singleton(StrategyManager::class);
        $this->app->singleton(DeploymentManager::class);
        $this->app->singleton(DeploymentRepository::class, JsonHistoryRepository::class);
        $this->app->singleton(PreflightManager::class);
        $this->app->singleton(HealthCheckRunner::class);

        $this->app->singleton(DriverManager::class, function (Container $app): DriverManager {
            $drivers = new DriverManager($app);
            $drivers->extend('local', static fn (Container $c) => $c->make(LocalDriver::class));
            $drivers->extend('ssh', static fn (Container $c) => $c->make(SshDriver::class));
            $drivers->extend('sftp', static fn (Container $c) => $c->make(SftpDriver::class));
            $drivers->extend('ftp', static fn (Container $c) => new FtpDriver($c->make(SecretRedactor::class), false));
            $drivers->extend('ftps', static fn (Container $c) => new FtpDriver($c->make(SecretRedactor::class), true));

            return $drivers;
        });

        $this->app->alias(DeploymentManager::class, 'desk-deploy');
    }

    public function packageBooted(): void
    {
        $this->app->make(Dispatcher::class)->listen([DeploymentCompleted::class, DeploymentFailed::class], [WebhookNotifier::class, 'handle']);

        if ($this->app->runningInConsole()) {
            $this->publishes([
                $this->package->basePath('/../resources/workflows') => base_path('.github/desk-deploy-workflows'),
            ], "{$this->package->shortName()}-workflows");
        }
    }
}
