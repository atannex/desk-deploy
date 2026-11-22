<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console;

use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Illuminate\Console\Command;

class InstallCommand extends Command
{
    protected $signature = 'deploy:install {--force : Overwrite an existing config/desk-deploy.php} {--no-init : Do not offer the interactive setup}';

    protected $description = 'Install Desk Deploy: publish the configuration and prepare local storage';

    /** @var list<string> */
    protected $aliases = ['desk-deploy:install'];

    public function handle(ConfigurationRepository $configuration): int
    {
        $configPath = config_path('desk-deploy.php');

        if (is_file($configPath) && ! $this->option('force')) {
            $this->components->info('config/desk-deploy.php already exists and was left untouched (use --force to overwrite it).');
        } else {
            $this->callSilently('vendor:publish', ['--tag' => 'desk-deploy-config', '--force' => (bool) $this->option('force')]);
            $this->components->info('Published config/desk-deploy.php');
        }

        $configuration->ensureStorage();
        $this->components->info('Prepared '.$configuration->storagePath().' (git-ignored)');

        if (! $this->option('no-init') && $this->input->isInteractive() && $this->confirm('Configure a deployment target now?', true)) {
            return $this->call('deploy:init');
        }

        $this->newLine();
        $this->line('<options=bold>Next steps</>');
        $this->line('  1. php artisan deploy:init            <fg=gray>configure a target interactively</>');
        $this->line('  2. php artisan deploy:doctor          <fg=gray>check the server and your machine</>');
        $this->line('  3. php artisan deploy --dry-run       <fg=gray>preview a deployment</>');
        $this->line('  4. php artisan deploy                 <fg=gray>deploy</>');

        return self::SUCCESS;
    }
}
