<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Drivers\Git;

use Atannex\DeskDeploy\Contracts\CommandExecutor;
use Atannex\DeskDeploy\Exceptions\GitException;
use Atannex\DeskDeploy\Process\ProcessResult;
use Atannex\DeskDeploy\Process\RemoteCommand;

/**
 * Git operations executed on a deployment target (clone, fetch, checkout,
 * status). Every ref is validated before it reaches the command line and
 * uncommitted changes are never discarded unless explicitly allowed.
 */
class GitClient
{
    public function __construct(
        private readonly CommandExecutor $executor,
        private readonly string $directory,
        private readonly int $timeout = 600,
        private readonly string $binary = 'git',
    ) {}

    public function isInstalled(): bool
    {
        return $this->executor->canExecute() && $this->run(['--version'], null)->successful();
    }

    public function isRepository(): bool
    {
        // "--git-dir" prints ".git" only at the top level of a checkout, so a
        // directory that merely sits inside another repository is not accepted.
        $result = $this->run(['rev-parse', '--git-dir']);

        return $result->successful() && trim($result->output) === '.git';
    }

    /**
     * Turns the (possibly non-empty) deployment directory into a checkout of
     * $repository. Unlike "git clone" this works when the directory already
     * holds Desk Deploy metadata or an untracked .env.
     */
    public function initialize(string $repository, string $remote): void
    {
        $this->assertRepositoryUrl($repository);
        $this->assertRef($remote);

        $this->mustRun(['init', '--quiet', $this->directory], null, 'git init');
        $this->mustRun(['remote', 'add', $remote, $repository], $this->directory, 'git remote add');
    }

    public function remoteUrl(string $remote): ?string
    {
        $this->assertRef($remote);
        $result = $this->run(['remote', 'get-url', $remote]);

        return $result->successful() ? trim($result->output) : null;
    }

    public function fetch(string $remote): void
    {
        $this->assertRef($remote);
        $this->mustRun(['fetch', '--prune', '--tags', $remote], $this->directory, 'git fetch');
    }

    /**
     * Resolves a branch (as remote/branch) or commit to a full commit hash.
     */
    public function resolve(string $remote, ?string $branch, ?string $commit): string
    {
        $ref = $commit ?? $remote.'/'.$branch;
        $this->assertRef($ref);

        $result = $this->run(['rev-parse', '--verify', '--quiet', $ref.'^{commit}']);

        if (! $result->successful() || trim($result->output) === '') {
            throw new GitException(sprintf('Git ref [%s] does not exist on the server after fetching.', $ref));
        }

        return trim($result->output);
    }

    public function head(): ?string
    {
        $result = $this->run(['rev-parse', 'HEAD']);

        return $result->successful() ? trim($result->output) : null;
    }

    /**
     * @return list<string> porcelain status lines for tracked, modified files
     */
    public function localChanges(): array
    {
        $result = $this->mustRun(['status', '--porcelain', '--untracked-files=no'], $this->directory, 'git status');

        return array_values(array_filter(array_map('trim', explode("\n", $result->output))));
    }

    /**
     * Checks out a commit (detached). Refuses when tracked files were modified
     * on the server unless $discardLocalChanges is true.
     */
    public function checkout(string $commit, bool $discardLocalChanges): void
    {
        if (preg_match('/^[0-9a-f]{7,64}$/', $commit) !== 1) {
            throw new GitException(sprintf('[%s] is not a commit hash.', $commit));
        }

        $changes = $this->localChanges();

        if ($changes !== [] && ! $discardLocalChanges) {
            throw new GitException(sprintf(
                'The server checkout has %d uncommitted change(s) (%s). Commit or remove them, or set git.discard_local_changes to true to overwrite them.',
                count($changes),
                implode(', ', array_slice($changes, 0, 5)),
            ));
        }

        $arguments = ['checkout', '--quiet', '--detach'];

        if ($changes !== []) {
            $arguments[] = '--force';
        }

        $arguments[] = $commit;
        $this->mustRun($arguments, $this->directory, 'git checkout');
    }

    /**
     * @param  list<string>  $arguments
     */
    private function run(array $arguments, ?string $directory = 'default'): ProcessResult
    {
        $directory = $directory === 'default' ? $this->directory : $directory;

        return $this->executor->execute(RemoteCommand::make([$this->binary, ...$arguments], $directory, ['GIT_TERMINAL_PROMPT' => '0']), $this->timeout);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function mustRun(array $arguments, ?string $directory, string $context): ProcessResult
    {
        $result = $this->run($arguments, $directory);

        if (! $result->successful()) {
            throw new GitException(sprintf('%s failed: %s', $context, trim($result->errorOutput ?: $result->output)));
        }

        return $result;
    }

    private function assertRef(string $ref): void
    {
        if ($ref === '' || str_starts_with($ref, '-') || preg_match('/^[A-Za-z0-9._\/@^~-]+$/', $ref) !== 1 || str_contains($ref, '..')) {
            throw new GitException(sprintf('[%s] is not a valid Git ref.', $ref));
        }
    }

    private function assertRepositoryUrl(string $repository): void
    {
        if (str_starts_with($repository, '-') || preg_match('/^(https:\/\/|ssh:\/\/|git@|file:\/\/|\/)[^\s]+$/', $repository) !== 1) {
            throw new GitException(sprintf('[%s] is not a supported repository URL (https://, ssh://, git@host:path, file:// or an absolute path).', $repository));
        }
    }
}
