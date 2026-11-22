<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Builders;

use Atannex\DeskDeploy\Contracts\BuildInterface;
use Atannex\DeskDeploy\Exceptions\BuildException;
use Atannex\DeskDeploy\Process\ProcessRunner;
use Atannex\DeskDeploy\Security\CommandValidator;

/**
 * Installs production PHP dependencies in the build workspace.
 */
class ComposerBuilder implements BuildInterface
{
    public function __construct(
        private readonly ProcessRunner $runner,
        private readonly CommandValidator $validator,
    ) {}

    public function name(): string
    {
        return 'composer';
    }

    public function enabled(BuildWorkspace $workspace): bool
    {
        return $workspace->environment->boolean('build.php.enabled', true) && $workspace->has('composer.json');
    }

    public function build(BuildWorkspace $workspace): void
    {
        $executable = (string) $workspace->environment->string('build.php.command', 'composer');
        $this->validator->assertExecutable($executable);

        $binary = $this->runner->find($executable)
            ?? throw new BuildException(sprintf('Composer executable [%s] was not found. Install Composer or set build.php.command.', $executable));

        if (! $workspace->has('composer.lock')) {
            $workspace->logger->warning('composer.lock is missing: dependencies will be resolved freshly instead of installed from a lock file.');
        }

        $arguments = array_map('strval', $workspace->environment->array('build.php.arguments'));
        $command = $this->validator->arguments([$binary, ...($arguments === [] ? ['install', '--no-dev', '--optimize-autoloader', '--no-interaction'] : $arguments)]);

        $workspace->logger->info('Installing Composer dependencies: '.implode(' ', array_slice($command, 1)));

        $this->runner->mustRun(
            $command,
            $workspace->path,
            ['COMPOSER_NO_INTERACTION' => '1'],
            $workspace->timeout(),
            fn (string $output) => $workspace->logger->debug(rtrim($output)),
            'Composer install',
        );

        if (! $workspace->has('vendor/autoload.php')) {
            throw new BuildException('Composer finished but vendor/autoload.php was not created.');
        }
    }
}
