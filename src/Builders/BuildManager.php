<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Builders;

use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Contracts\BuildInterface;
use Atannex\DeskDeploy\Deployment\DeploymentLogger;
use Atannex\DeskDeploy\Exceptions\BuildException;
use Atannex\DeskDeploy\Security\ArtifactIntegrityVerifier;
use Atannex\DeskDeploy\Support\Filesystem;
use Atannex\DeskDeploy\Transfers\ExclusionMatcher;

/**
 * Produces the deployable directory for every build mode.
 *
 *  - local:    sources copied to an isolated workspace, composer + node run there
 *  - ci:       the project directory itself (already built by CI)
 *  - remote:   sources copied to a workspace; dependencies are installed on the target later
 *  - artifact: a prebuilt, checksum-verified zip extracted into a workspace
 *
 * The developer's project directory is never modified.
 */
class BuildManager
{
    /**
     * Never deployed or packaged, whatever transfer.exclude / transfer.include
     * say (environment lists replace the global list wholesale, and include
     * patterns could otherwise re-add them). Environment files (.env,
     * .env.* except .env.example) are excluded at any depth as well.
     */
    public const ALWAYS_EXCLUDED = ['.git/', 'auth.json', '.npmrc', '.git-credentials', '.netrc'];

    /** Configuration keys naming local files that hold credentials. */
    private const CREDENTIAL_FILE_KEYS = ['shared.env_file', 'build.env_file', 'connection.private_key', 'connection.known_hosts'];

    /** @var list<BuildInterface> */
    private array $steps;

    public function __construct(
        private readonly ConfigurationRepository $configuration,
        private readonly SourceCollector $sources,
        private readonly ArtifactBuilder $artifacts,
        private readonly ArtifactIntegrityVerifier $verifier,
        private readonly Filesystem $files,
        ComposerBuilder $composer,
        NodeBuilder $node,
    ) {
        $this->steps = [$composer, $node];
    }

    public function resolveMode(EnvironmentConfiguration $environment, ?string $override = null): BuildMode
    {
        $mode = $override ?? $environment->buildMode();

        return BuildMode::tryFrom($mode)
            ?? throw new BuildException(sprintf('Unknown build mode [%s]. Use local, ci, remote or artifact.', $mode));
    }

    /**
     * @param  string|null  $ref  Git ref to build from (branch or commit); null uses the configured source
     * @param  string|null  $artifact  prebuilt artifact for the artifact mode
     * @param  bool  $runSteps  false skips composer/node (--skip-build)
     */
    public function build(
        EnvironmentConfiguration $environment,
        BuildMode $mode,
        DeploymentLogger $logger,
        string $buildId,
        ?string $ref = null,
        ?string $artifact = null,
        bool $runSteps = true,
    ): BuildResult {
        $projectPath = base_path();

        return match ($mode) {
            BuildMode::CI => $this->fromCheckout($projectPath, $logger, $ref),
            BuildMode::ARTIFACT => $this->fromArtifact($environment, $logger, $buildId, $artifact),
            BuildMode::LOCAL, BuildMode::REMOTE => $this->inWorkspace($environment, $mode, $logger, $buildId, $projectPath, $ref, $runSteps && $mode === BuildMode::LOCAL),
        };
    }

    /**
     * Packages a build result into a zip artifact (with .sha256 sidecar).
     */
    public function package(BuildResult $build, EnvironmentConfiguration $environment, string $output): BuildResult
    {
        if (str_starts_with($output, $this->artifactRoot().'/')) {
            $this->files->ensureDirectory($this->artifactRoot(), 0700);
        }

        $artifact = $this->artifacts->package(
            $build->directory,
            $this->matcher($environment),
            $output,
            array_filter(['commit' => $build->commit, 'build_mode' => $build->mode->value]),
        );

        return new BuildResult($build->mode, $build->directory, $artifact->path, $artifact->checksum, $build->commit, $artifact->fileCount, $artifact->uncompressedBytes);
    }

    /**
     * The matcher used for everything that is transferred from a build directory.
     */
    public function matcher(EnvironmentConfiguration $environment): ExclusionMatcher
    {
        return new ExclusionMatcher(
            $environment->strings('transfer.exclude'),
            $environment->strings('transfer.include'),
            [...$this->forcedExcludes(base_path(), $environment), ...self::ALWAYS_EXCLUDED],
            // Secrets are uploaded only through shared.env_file, even when a
            // custom exclude list forgets them or an include pattern re-adds them.
            excludeEnvironmentFiles: true,
        );
    }

    public function workspaceRoot(): string
    {
        return $this->configuration->storagePath('builds');
    }

    public function artifactRoot(): string
    {
        return $this->configuration->storagePath('artifacts');
    }

    /**
     * Desk Deploy's own storage must never end up in a build, even when it
     * is configured inside the project; neither must credential files the
     * environment references (shared.env_file, build.env_file,
     * connection.private_key, connection.known_hosts) when they live inside
     * the project.
     *
     * @return list<string> root-anchored patterns relative to $projectPath
     */
    public function forcedExcludes(string $projectPath, ?EnvironmentConfiguration $environment = null): array
    {
        $project = rtrim($projectPath, '/');
        $paths = [rtrim($this->configuration->storagePath(), '/')];

        foreach ($environment === null ? [] : self::CREDENTIAL_FILE_KEYS as $key) {
            $value = $environment->string($key);

            // Inline key material is not a path.
            if ($value === null || trim($value) === '' || str_contains($value, "\n") || str_contains($value, '-----BEGIN')) {
                continue;
            }

            $value = trim($value);

            if (str_starts_with($value, '~/')) {
                $value = (getenv('HOME') ?: '').substr($value, 1);
            }

            $absolute = str_starts_with($value, '/') ? $value : $project.'/'.$value;
            $paths[] = (realpath($absolute) ?: $absolute);
        }

        $excludes = [];
        $realProject = realpath($project) ?: $project;

        foreach ($paths as $index => $path) {
            foreach (array_unique([$project, $realProject]) as $root) {
                if (! str_starts_with($path, $root.'/')) {
                    continue;
                }

                $relative = substr($path, strlen($root) + 1);

                if (str_contains($relative, '/../') || str_starts_with($relative, '../') || $relative === '') {
                    continue;
                }

                // Storage (index 0) is a directory; credential paths are files.
                $excludes[] = '/'.self::escapeGlob($relative).($index === 0 ? '/' : '');
            }
        }

        return array_values(array_unique($excludes));
    }

    private static function escapeGlob(string $path): string
    {
        return (string) preg_replace('/([*?\[])/', '[$1]', $path);
    }

    private function fromCheckout(string $projectPath, DeploymentLogger $logger, ?string $ref): BuildResult
    {
        if ($ref !== null) {
            throw new BuildException('Build mode "ci" deploys the current checkout; check out the desired ref in CI instead of passing --branch/--commit.');
        }

        if (! is_file($projectPath.'/vendor/autoload.php')) {
            throw new BuildException('Build mode "ci" expects dependencies to be installed already, but vendor/autoload.php is missing. Run "composer install --no-dev" first.');
        }

        $logger->info('Using the current checkout as the build (mode: ci).');

        return new BuildResult(BuildMode::CI, $projectPath, commit: $this->sources->currentCommit($projectPath));
    }

    private function inWorkspace(EnvironmentConfiguration $environment, BuildMode $mode, DeploymentLogger $logger, string $buildId, string $projectPath, ?string $ref, bool $runSteps): BuildResult
    {
        $this->files->ensureDirectory($this->workspaceRoot(), 0700);
        $workspacePath = $this->files->makeTemporaryDirectory($this->workspaceRoot(), $buildId);

        try {
            $commit = $this->sources->collect($projectPath, $workspacePath, $environment, $logger, $ref, $this->forcedExcludes($projectPath, $environment));
            $workspace = new BuildWorkspace($workspacePath, $environment, $logger);

            if ($runSteps) {
                $this->runSteps($workspace, $projectPath);
            } elseif ($mode === BuildMode::LOCAL) {
                $logger->warning('Build steps were skipped (--skip-build); sources are deployed as they are.');
            }

            return new BuildResult($mode, $workspacePath, commit: $commit);
        } catch (\Throwable $exception) {
            $this->files->deleteDirectoryWithin($this->workspaceRoot(), $workspacePath);

            throw $exception;
        }
    }

    private function runSteps(BuildWorkspace $workspace, string $projectPath): void
    {
        $envFile = $workspace->environment->string('build.env_file');
        $temporaryEnv = $workspace->path.'/.env';

        if ($envFile !== null) {
            $source = str_starts_with($envFile, '/') ? $envFile : $projectPath.'/'.$envFile;

            if (! is_file($source) || ! @copy($source, $temporaryEnv)) {
                throw new BuildException(sprintf('Build environment file [%s] could not be read.', $envFile));
            }

            @chmod($temporaryEnv, 0600);
        }

        try {
            foreach ($this->steps as $step) {
                if ($step->enabled($workspace)) {
                    $step->build($workspace);
                } else {
                    $workspace->logger->debug(sprintf('Build step [%s] is disabled or not applicable.', $step->name()));
                }
            }
        } finally {
            // The build-time .env must never be deployed.
            if ($envFile !== null) {
                @unlink($temporaryEnv);
            }
        }
    }

    private function fromArtifact(EnvironmentConfiguration $environment, DeploymentLogger $logger, string $buildId, ?string $artifact): BuildResult
    {
        $artifact ??= $environment->string('build.artifact.path');

        if ($artifact === null || ! is_file($artifact)) {
            throw new BuildException($artifact === null
                ? 'Build mode "artifact" requires an artifact: pass --artifact=path/to/build.zip or set build.artifact.path.'
                : sprintf('Artifact [%s] does not exist.', $artifact));
        }

        $expected = $environment->string('build.artifact.checksum') ?? $this->verifier->sidecarChecksum($artifact);

        if ($expected === null) {
            throw new BuildException(sprintf(
                'No checksum is available for artifact [%s]. Provide build.artifact.checksum or a "%s.sha256" file (deploy:build creates one).',
                basename($artifact),
                basename($artifact),
            ));
        }

        $this->verifier->verifyChecksum($artifact, $expected);
        $contents = $this->verifier->inspect($artifact);
        $logger->info(sprintf('Artifact %s verified (%d files, SHA-256 %s).', basename($artifact), $contents['files'], substr($this->verifier->checksum($artifact), 0, 16)));

        $this->files->ensureDirectory($this->workspaceRoot(), 0700);
        $workspacePath = $this->files->makeTemporaryDirectory($this->workspaceRoot(), $buildId);

        try {
            $this->artifacts->extract($artifact, $workspacePath);
        } catch (\Throwable $exception) {
            $this->files->deleteDirectoryWithin($this->workspaceRoot(), $workspacePath);

            throw $exception;
        }

        $metadata = $this->artifacts->metadata($artifact);

        return new BuildResult(
            BuildMode::ARTIFACT,
            $workspacePath,
            $artifact,
            $this->verifier->checksum($artifact),
            is_string($metadata['commit'] ?? null) ? $metadata['commit'] : null,
            $contents['files'],
            $contents['bytes'],
        );
    }
}
