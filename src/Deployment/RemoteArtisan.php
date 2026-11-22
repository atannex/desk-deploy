<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment;

use Atannex\DeskDeploy\Exceptions\ProcessFailedException;
use Atannex\DeskDeploy\Process\ProcessResult;
use Atannex\DeskDeploy\Process\RemoteCommand;
use Atannex\DeskDeploy\Security\CommandValidator;

/**
 * Runs Artisan and Composer on the target inside the application directory.
 */
class RemoteArtisan
{
    public function __construct(
        private readonly CommandValidator $validator,
    ) {}

    /**
     * @param  string|list<string>  $command  e.g. "migrate --force"
     */
    public function run(DeploymentContext $context, string|array $command, ?string $directory = null): ProcessResult
    {
        $arguments = $this->validator->artisan($command);
        $directory ??= $context->applicationPath();
        $remote = RemoteCommand::make([$context->environment->phpBinary(), 'artisan', ...$arguments], $directory);

        $context->logger->info('php artisan '.implode(' ', $arguments));
        $result = $context->connection()->execute($remote, $context->environment->commandTimeout());

        if (trim($result->output) !== '') {
            $context->logger->debug(trim($result->output));
        }

        if (! $result->successful()) {
            throw ProcessFailedException::fromResult($result, 'php artisan '.$arguments[0]);
        }

        return $result;
    }

    /**
     * @param  list<string>  $arguments
     */
    public function composer(DeploymentContext $context, array $arguments, ?string $directory = null): ProcessResult
    {
        $composer = $context->environment->composerBinary();
        $this->validator->assertExecutable($composer);
        $remote = RemoteCommand::make([$composer, ...$arguments], $directory ?? $context->applicationPath(), ['COMPOSER_NO_INTERACTION' => '1']);

        $context->logger->info('composer '.implode(' ', $arguments));
        $result = $context->connection()->execute($remote, $context->environment->commandTimeout());

        if (! $result->successful()) {
            throw ProcessFailedException::fromResult($result, 'composer '.$arguments[0]);
        }

        return $result;
    }
}
