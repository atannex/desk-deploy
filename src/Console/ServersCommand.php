<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console;

use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Illuminate\Console\Command;

class ServersCommand extends Command
{
    protected $signature = 'deploy:servers';

    protected $description = 'List the configured deployment environments';

    /** @var list<string> */
    protected $aliases = ['desk-deploy:servers'];

    public function handle(ConfigurationRepository $configuration, SecretRedactor $redactor): int
    {
        $names = $configuration->environmentNames();

        if ($names === []) {
            $this->components->warn('No environments are configured. Run "php artisan deploy:init".');

            return self::SUCCESS;
        }

        $default = $configuration->defaultEnvironment();
        $rows = [];

        foreach ($names as $name) {
            $environment = $configuration->environment($name);
            $host = $environment->host();
            $rows[] = [
                $name.($name === $default ? ' (default)' : ''),
                $environment->driver(),
                $environment->strategy(),
                $host === null ? '' : $redactor->redact($host).':'.$environment->integer('connection.port', 22),
                $environment->path(),
                $environment->buildMode(),
                $redactor->redact($environment->url() ?? ''),
            ];
        }

        $this->table(['Environment', 'Driver', 'Strategy', 'Host', 'Path', 'Build', 'URL'], $rows);

        return self::SUCCESS;
    }
}
