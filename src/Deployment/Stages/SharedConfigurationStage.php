<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Deployment\Stages;

use Atannex\DeskDeploy\Contracts\PipelineStage;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageOutcome;
use Atannex\DeskDeploy\Exceptions\ConfigurationException;
use Atannex\DeskDeploy\Releases\ReleaseManager;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Dotenv\Dotenv;
use Throwable;

/**
 * Uploads the configured production .env (if any) and, for atomic
 * deployments, links shared files and directories into the release.
 */
final class SharedConfigurationStage implements PipelineStage
{
    public function __construct(
        private readonly ReleaseManager $releases,
        private readonly SecretRedactor $redactor,
    ) {}

    public function stage(): DeploymentStage
    {
        return DeploymentStage::SHARED_CONFIGURATION;
    }

    public function handle(DeploymentContext $context): StageOutcome
    {
        $actions = [];
        $envFile = $context->environment->string('shared.env_file');

        if ($envFile !== null) {
            $this->uploadEnvironmentFile($context, $envFile);
            $actions[] = '.env uploaded';
        }

        if ($context->strategy->name() === 'atomic') {
            $this->releases->linkShared($context);
            $actions[] = 'linked '.implode(', ', [...$context->environment->sharedFiles(), ...$context->environment->sharedDirectories()]);
        }

        return $actions === [] ? StageOutcome::skipped('Nothing to link') : StageOutcome::passed(implode('; ', $actions));
    }

    private function uploadEnvironmentFile(DeploymentContext $context, string $envFile): void
    {
        $local = str_starts_with($envFile, '/') ? $envFile : base_path($envFile);

        if (! is_file($local)) {
            throw new ConfigurationException(sprintf('shared.env_file [%s] does not exist.', $envFile));
        }

        $this->registerSecrets($local, $envFile);

        $connection = $context->connection();
        $remote = $context->strategy->name() === 'atomic'
            ? $context->layout->shared('.env')
            : $context->layout->within($context->environment->path(), '.env');

        $connection->makeDirectory(dirname($remote));
        $temporary = $remote.'.desk-deploy-'.bin2hex(random_bytes(3));
        $permissions = $context->environment->get('shared.env_permissions');
        $restrict = is_int($permissions) && $connection->supportsPermissions();

        try {
            if ($restrict) {
                // Restrict the file while it is still empty, so the secrets are
                // never readable with the server's default permissions.
                // Overwriting an existing file keeps its mode (SFTP, local, FTP).
                $connection->put($temporary, '');
                $connection->chmod($temporary, $permissions);
            }

            $connection->upload($local, $temporary);

            if ($restrict) {
                // Some servers recreate the file on overwrite; enforce the mode again.
                $connection->chmod($temporary, $permissions);
            }

            $connection->rename($temporary, $remote);
        } catch (Throwable $exception) {
            try {
                $connection->delete($temporary);
            } catch (Throwable) {
                // The temporary file may not exist; the original error matters.
            }

            throw $exception;
        }

        $context->logger->info(sprintf('Uploaded %s to %s', $envFile, $remote));
    }

    /**
     * Validates the file before it reaches the server (a dotenv parse error
     * there would quote the offending value in logs) and registers its
     * secret values so they are masked if any later output repeats them.
     */
    private function registerSecrets(string $local, string $envFile): void
    {
        $contents = (string) file_get_contents($local);

        if (class_exists(Dotenv::class)) {
            try {
                $values = Dotenv::parse($contents);
            } catch (Throwable) {
                // The parser message quotes the value; never repeat it.
                throw new ConfigurationException(sprintf('shared.env_file [%s] is not a valid dotenv file. Check quoting and whitespace in its values (for example, quote values that contain spaces).', $envFile));
            }
        } else {
            $values = [];

            foreach (preg_split('/\R/', $contents) ?: [] as $line) {
                if (preg_match('/^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_.]*)\s*=\s*(.*)$/', $line, $match) === 1) {
                    $values[$match[1]] = trim($match[2], " \t\"'");
                }
            }
        }

        foreach ($values as $name => $value) {
            if (is_string($value) && SecretRedactor::isSensitiveEnvironmentVariable((string) $name)) {
                $this->redactor->register($value);
                $this->redactor->registerUrlCredentials($value);
            } elseif (is_string($value)) {
                // DATABASE_URL=mysql://user:pass@host and similar.
                $this->redactor->registerUrlCredentials($value);
            }
        }
    }
}
