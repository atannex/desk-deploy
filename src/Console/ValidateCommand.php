<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console;

use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Configuration\ConfigurationValidator;
use Atannex\DeskDeploy\Exceptions\DeploymentException;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Illuminate\Console\Command;

class ValidateCommand extends Command
{
    protected $signature = 'deploy:validate {environment? : The environment to validate} {--all : Validate every environment}';

    protected $description = 'Validate deployment configuration without connecting or deploying';

    /** @var list<string> */
    protected $aliases = ['desk-deploy:validate'];

    public function handle(ConfigurationRepository $configuration, ConfigurationValidator $validator, SecretRedactor $redactor): int
    {
        $names = $this->option('all')
            ? $configuration->environmentNames()
            : [is_string($this->argument('environment')) ? $this->argument('environment') : $configuration->defaultEnvironment()];

        $failed = false;

        foreach ($names as $name) {
            try {
                $result = $validator->validate($configuration->environment($name));
            } catch (DeploymentException $exception) {
                $this->components->error($redactor->redact($exception->getMessage()));
                $failed = true;

                continue;
            }

            if ($result->passes()) {
                $this->components->info(sprintf('[%s] configuration is valid.', $name));
            } else {
                $failed = true;
                $this->components->error(sprintf('[%s] configuration is invalid:', $name));
                $this->components->bulletList(array_map($redactor->redact(...), $result->errors));
            }

            foreach ($result->warnings as $warning) {
                $this->components->warn($redactor->redact($warning));
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
