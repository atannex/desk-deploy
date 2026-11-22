<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console;

use Atannex\DeskDeploy\Console\Concerns\RendersDeployment;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Deployment\DeploymentOptions;
use Atannex\DeskDeploy\Exceptions\DeploymentException;
use Illuminate\Console\Command;

class CleanupCommand extends Command
{
    use RendersDeployment;

    protected $signature = 'deploy:cleanup
        {environment? : The environment to clean up}
        {--hours=24 : Remove local build workspaces and artifacts older than this many hours}
        {--force : Break a stale deployment lock}';

    protected $description = 'Remove old releases (never the active one) and temporary build files';

    /** @var list<string> */
    protected $aliases = ['desk-deploy:cleanup'];

    public function handle(DeploymentManager $manager): int
    {
        $name = is_string($this->argument('environment')) ? $this->argument('environment') : null;

        try {
            $environment = $manager->environment($name);
        } catch (DeploymentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->header('DESK DEPLOY — CLEANUP', $environment);

        $result = $manager->cleanup(
            $name,
            max(0, (int) $this->option('hours')) * 3600,
            new DeploymentOptions(force: (bool) $this->option('force')),
            new ConsoleObserver($this, $this->output),
        );

        $this->summary($result);

        return $result->successful() ? self::SUCCESS : self::FAILURE;
    }
}
