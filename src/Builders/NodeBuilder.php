<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Builders;

use Atannex\DeskDeploy\Contracts\BuildInterface;
use Atannex\DeskDeploy\Exceptions\BuildException;
use Atannex\DeskDeploy\Process\ProcessRunner;
use Atannex\DeskDeploy\Security\CommandValidator;

/**
 * Installs JavaScript dependencies and builds frontend assets with the
 * project's package manager (npm, pnpm, yarn or bun).
 */
class NodeBuilder implements BuildInterface
{
    private const LOCK_FILES = [
        'pnpm-lock.yaml' => 'pnpm',
        'bun.lockb' => 'bun',
        'bun.lock' => 'bun',
        'yarn.lock' => 'yarn',
        'package-lock.json' => 'npm',
    ];

    public function __construct(
        private readonly ProcessRunner $runner,
        private readonly CommandValidator $validator,
    ) {}

    public function name(): string
    {
        return 'node';
    }

    public function enabled(BuildWorkspace $workspace): bool
    {
        $setting = $workspace->environment->get('build.node.enabled', 'auto');

        if ($setting === 'auto') {
            $package = $workspace->json('package.json');

            return is_array($package['scripts'] ?? null) && isset($package['scripts']['build']);
        }

        return filter_var($setting, FILTER_VALIDATE_BOOL) && $workspace->has('package.json');
    }

    public function packageManager(BuildWorkspace $workspace): string
    {
        $configured = $workspace->environment->string('build.node.package_manager');

        if ($configured !== null) {
            if (! in_array($configured, ['npm', 'pnpm', 'yarn', 'bun'], true)) {
                throw new BuildException(sprintf('Unsupported package manager [%s]. Use npm, pnpm, yarn or bun.', $configured));
            }

            return $configured;
        }

        $package = $workspace->json('package.json');

        // Corepack style "packageManager": "pnpm@9.1.0"
        if (is_string($package['packageManager'] ?? null)) {
            $name = explode('@', $package['packageManager'])[0];

            if (in_array($name, ['npm', 'pnpm', 'yarn', 'bun'], true)) {
                return $name;
            }
        }

        foreach (self::LOCK_FILES as $file => $manager) {
            if ($workspace->has($file)) {
                return $manager;
            }
        }

        return 'npm';
    }

    /**
     * @return list<string>
     */
    public function installCommand(BuildWorkspace $workspace, string $manager): array
    {
        $configured = $workspace->environment->get('build.node.install_command');

        if (is_string($configured) || is_array($configured)) {
            /** @var string|list<string> $configured */
            return $this->validator->arguments($configured);
        }

        return match ($manager) {
            'npm' => $workspace->has('package-lock.json') ? ['npm', 'ci'] : ['npm', 'install'],
            'pnpm' => ['pnpm', 'install', '--frozen-lockfile'],
            'yarn' => $workspace->has('.yarnrc.yml') ? ['yarn', 'install', '--immutable'] : ['yarn', 'install', '--frozen-lockfile'],
            'bun' => ['bun', 'install', '--frozen-lockfile'],
            default => throw new BuildException(sprintf('Unsupported package manager [%s].', $manager)),
        };
    }

    /**
     * @return list<string>
     */
    public function buildCommand(BuildWorkspace $workspace, string $manager): array
    {
        $configured = $workspace->environment->get('build.node.build_command');

        if (is_string($configured) || is_array($configured)) {
            /** @var string|list<string> $configured */
            return $this->validator->arguments($configured);
        }

        return [$manager, 'run', 'build'];
    }

    public function build(BuildWorkspace $workspace): void
    {
        $manager = $this->packageManager($workspace);

        foreach ([$this->installCommand($workspace, $manager), $this->buildCommand($workspace, $manager)] as $command) {
            $binary = $this->runner->find($command[0])
                ?? throw new BuildException(sprintf(
                    'Frontend build requires [%s], which was not found. Install it, build assets in CI (build mode "ci"), or set build.node.enabled to false if compiled assets are committed.',
                    $command[0],
                ));

            $command[0] = $binary;
            $workspace->logger->info('Running '.implode(' ', [basename($binary), ...array_slice($command, 1)]));

            $this->runner->mustRun(
                $command,
                $workspace->path,
                ['CI' => '1'],
                $workspace->timeout(),
                fn (string $output) => $workspace->logger->debug(rtrim($output)),
                'Frontend build',
            );
        }
    }
}
