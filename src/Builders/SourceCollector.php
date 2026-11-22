<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Builders;

use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Deployment\DeploymentLogger;
use Atannex\DeskDeploy\Exceptions\BuildException;
use Atannex\DeskDeploy\Process\ProcessRunner;
use Atannex\DeskDeploy\Transfers\ExclusionMatcher;
use Atannex\DeskDeploy\Transfers\FileSynchronizer;

/**
 * Copies the application sources into an isolated build workspace, either
 * from the working tree or from a Git ref (via "git archive").
 */
class SourceCollector
{
    /** Never copied into a workspace: rebuilt there, or environment specific. */
    private const WORKSPACE_EXCLUDES = [
        '/vendor/',
        'node_modules/',
        '.git/',
        '/bootstrap/cache/*.php',
        '/public/hot',
    ];

    /**
     * Never copied into a workspace, whatever the include patterns say.
     * (auth.json and .npmrc are copied: Composer and npm may need them to
     * reach private registries; they are excluded from packaging instead.)
     */
    private const WORKSPACE_FORCED = ['.git/', '.git-credentials', '.netrc'];

    /** Registry credentials the build steps may need (never packaged: BuildManager::ALWAYS_EXCLUDED and transfer.exclude). */
    private const WORKSPACE_INCLUDES = ['/auth.json', '/.npmrc', '/.yarnrc.yml'];

    public function __construct(
        private readonly ProcessRunner $runner,
        private readonly FileSynchronizer $synchronizer,
        private readonly ArtifactBuilder $artifacts,
    ) {}

    /**
     * @param  list<string>  $forcedExcludes  paths relative to the project that must never be copied
     * @return string|null the commit the sources come from, when known
     */
    public function collect(
        string $projectPath,
        string $workspace,
        EnvironmentConfiguration $environment,
        DeploymentLogger $logger,
        ?string $ref = null,
        array $forcedExcludes = [],
    ): ?string {
        $source = $ref !== null ? 'git' : (string) $environment->string('build.source', 'working_tree');

        return match ($source) {
            'working_tree' => $this->fromWorkingTree($projectPath, $workspace, $environment, $logger, $forcedExcludes),
            'git' => $this->fromGit($projectPath, $workspace, $ref ?? 'HEAD', $logger),
            default => throw new BuildException(sprintf('Unknown build source [%s]. Use "working_tree" or "git".', $source)),
        };
    }

    public function currentCommit(string $projectPath): ?string
    {
        if (! is_dir($projectPath.'/.git') && ! is_file($projectPath.'/.git')) {
            return null;
        }

        $git = $this->runner->find('git');

        if ($git === null) {
            return null;
        }

        $result = $this->runner->run([$git, 'rev-parse', 'HEAD'], $projectPath, [], 30);

        return $result->successful() ? trim($result->output) : null;
    }

    /**
     * @param  list<string>  $forcedExcludes
     */
    private function fromWorkingTree(string $projectPath, string $workspace, EnvironmentConfiguration $environment, DeploymentLogger $logger, array $forcedExcludes): ?string
    {
        $matcher = new ExclusionMatcher(
            [...self::WORKSPACE_EXCLUDES, ...$environment->strings('transfer.exclude')],
            [...$environment->strings('transfer.include'), ...self::WORKSPACE_INCLUDES],
            [...$forcedExcludes, ...self::WORKSPACE_FORCED],
            excludeEnvironmentFiles: true,
        );

        $allowList = $environment->boolean('transfer.respect_gitignore') ? $this->gitFiles($projectPath) : null;
        $index = $this->synchronizer->scan($projectPath, $matcher, $allowList);

        foreach ($index->files as $file) {
            $relative = $file->path;
            $destination = $workspace.'/'.$relative;

            if (! is_dir(dirname($destination)) && ! @mkdir(dirname($destination), 0755, true) && ! is_dir(dirname($destination))) {
                throw new BuildException(sprintf('Unable to create workspace directory for [%s].', $relative));
            }

            if (! @copy($file->absolutePath, $destination)) {
                throw new BuildException(sprintf('Unable to copy [%s] into the build workspace.', $relative));
            }

            @chmod($destination, $file->mode);
        }

        $logger->info(sprintf('Copied %d source files into the build workspace.', $index->count()));

        if ($index->symlinks !== []) {
            $logger->warning('Symbolic links are never deployed and were skipped: '.implode(', ', array_slice($index->symlinks, 0, 10)));
        }

        $commit = $this->currentCommit($projectPath);

        if ($commit !== null && $this->isDirty($projectPath)) {
            $logger->warning('The working tree has uncommitted changes; they are included in this build.');
        }

        return $commit;
    }

    private function fromGit(string $projectPath, string $workspace, string $ref, DeploymentLogger $logger): string
    {
        $git = $this->runner->find('git') ?? throw new BuildException('Building from a Git ref requires git to be installed locally.');

        if (str_starts_with($ref, '-')) {
            throw new BuildException(sprintf('[%s] is not a valid Git ref.', $ref));
        }

        $verify = $this->runner->run([$git, 'rev-parse', '--verify', '--quiet', $ref.'^{commit}'], $projectPath, [], 30);

        if (! $verify->successful()) {
            throw new BuildException(sprintf('Git ref [%s] does not exist in %s.', $ref, $projectPath));
        }

        $commit = trim($verify->output);
        $archive = $workspace.'.source.zip';

        try {
            // Create the archive file privately first; git keeps the mode when it truncates it.
            if (@touch($archive)) {
                @chmod($archive, 0600);
            }

            $this->runner->mustRun([$git, 'archive', '--format=zip', '-o', $archive, $commit], $projectPath, [], 300, null, 'git archive');
            // Source archives may contain committed .env.* files; packaging excludes them later.
            $this->artifacts->extract($archive, $workspace, false);
        } finally {
            @unlink($archive);
        }

        $logger->info(sprintf('Exported %s (%s) into the build workspace.', $ref, substr($commit, 0, 12)));

        return $commit;
    }

    /**
     * @return array<string, true>
     */
    private function gitFiles(string $projectPath): array
    {
        $git = $this->runner->find('git') ?? throw new BuildException('transfer.respect_gitignore requires git to be installed locally.');
        $result = $this->runner->mustRun([$git, 'ls-files', '--cached', '--others', '--exclude-standard', '-z'], $projectPath, [], 120, null, 'git ls-files');

        $files = [];

        foreach (explode("\0", $result->output) as $file) {
            if ($file !== '') {
                $files[$file] = true;
            }
        }

        return $files;
    }

    private function isDirty(string $projectPath): bool
    {
        $git = $this->runner->find('git');

        if ($git === null) {
            return false;
        }

        $result = $this->runner->run([$git, 'status', '--porcelain', '--untracked-files=no'], $projectPath, [], 60);

        return $result->successful() && trim($result->output) !== '';
    }
}
