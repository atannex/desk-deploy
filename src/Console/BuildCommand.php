<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console;

use Atannex\DeskDeploy\Builders\BuildManager;
use Atannex\DeskDeploy\Builders\BuildMode;
use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Console\Concerns\RendersDeployment;
use Atannex\DeskDeploy\Deployment\DeploymentLogger;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Support\Duration;
use Atannex\DeskDeploy\Support\Filesystem;
use Illuminate\Console\Command;
use Illuminate\Log\LogManager;
use Throwable;

class BuildCommand extends Command
{
    use RendersDeployment;

    protected $signature = 'deploy:build
        {environment? : Environment whose build settings are used}
        {--mode= : local (isolated workspace) or ci (package the current, already built checkout)}
        {--output= : Path of the zip to create (a .sha256 file is written next to it)}
        {--branch= : Build from a Git branch instead of the working tree}
        {--commit= : Build from a Git commit instead of the working tree}
        {--skip-build : Package sources without running composer/node}';

    protected $description = 'Build a deployable, checksummed artifact of the application';

    /** @var list<string> */
    protected $aliases = ['desk-deploy:build'];

    public function handle(ConfigurationRepository $configuration, BuildManager $builds, Filesystem $files, SecretRedactor $redactor, LogManager $log): int
    {
        try {
            $environment = $configuration->environment(is_string($this->argument('environment')) ? $this->argument('environment') : null);
            $mode = $builds->resolveMode($environment, is_string($this->option('mode')) ? $this->option('mode') : null);

            if (! in_array($mode, [BuildMode::LOCAL, BuildMode::CI], true)) {
                $this->components->error('deploy:build supports the "local" and "ci" modes.');

                return self::FAILURE;
            }

            $logger = new DeploymentLogger($log->driver(), $redactor);
            $logger->observe(new ConsoleObserver($this, $this->output));
            $ref = $this->option('commit') ?: $this->option('branch') ?: null;
            $started = microtime(true);

            $this->components->info(sprintf('Building %s (%s)...', $environment->name, $mode->label()));
            $build = $builds->build($environment, $mode, $logger, 'artifact-'.date('YmdHis'), is_string($ref) ? $ref : null, null, ! $this->option('skip-build'));

            try {
                $output = $this->option('output');
                $output = is_string($output) && $output !== ''
                    ? (str_starts_with($output, '/') ? $output : base_path($output))
                    : $builds->artifactRoot().'/'.preg_replace('/[^A-Za-z0-9_.-]/', '-', (string) config('app.name', 'app')).'-'.date('YmdHis').'.zip';

                $packaged = $builds->package($build, $environment, $output);
            } finally {
                if ($build->directory !== base_path()) {
                    $files->deleteDirectoryWithin($builds->workspaceRoot(), $build->directory);
                }
            }
        } catch (Throwable $exception) {
            $this->components->error($redactor->redact($exception->getMessage()));

            return self::FAILURE;
        }

        $this->newLine();
        $this->components->twoColumnDetail('Artifact', (string) $packaged->artifactPath);
        $this->components->twoColumnDetail('SHA-256', (string) $packaged->checksum);
        $this->components->twoColumnDetail('Files', (string) $packaged->fileCount);
        $this->components->twoColumnDetail('Size', Duration::bytes((int) filesize((string) $packaged->artifactPath)).' ('.Duration::bytes($packaged->totalBytes).' uncompressed)');
        $this->components->twoColumnDetail('Commit', $packaged->commit !== null ? substr($packaged->commit, 0, 12) : 'unknown');
        $this->components->twoColumnDetail('Duration', Duration::format(microtime(true) - $started));
        $this->newLine();
        $this->line(sprintf('<fg=gray>Deploy it with: php artisan deploy %s --build=artifact --artifact=%s</>', $environment->name, $packaged->artifactPath));

        return self::SUCCESS;
    }
}
