<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console;

use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Deployment\DeploymentManager;
use Atannex\DeskDeploy\Exceptions\DeploymentException;
use Atannex\DeskDeploy\Support\Duration;
use Illuminate\Console\Command;

class StatusCommand extends Command
{
    protected $signature = 'deploy:status {environment? : The environment to inspect}';

    protected $description = 'Show the active release, recent releases and capabilities of an environment';

    /** @var list<string> */
    protected $aliases = ['desk-deploy:status'];

    public function handle(DeploymentManager $manager): int
    {
        $name = is_string($this->argument('environment')) ? $this->argument('environment') : null;

        try {
            $status = $manager->status($name);
        } catch (DeploymentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $environment = $status->environment;
        $last = $status->lastDeployment;
        $previous = $status->previousRelease();

        $this->newLine();
        $this->components->twoColumnDetail('<options=bold>Environment</>', $environment->name);
        $this->components->twoColumnDetail('Server', $status->target ?? ($environment->host() ?? $environment->path()));
        $this->components->twoColumnDetail('Driver', $environment->driver());
        $this->components->twoColumnDetail('Strategy', $environment->strategy());
        $this->components->twoColumnDetail('Path', $environment->path());
        $this->components->twoColumnDetail('Active release', $status->activeRelease ?? '<fg=gray>none</>');
        $this->components->twoColumnDetail('Previous release', $previous->id ?? '<fg=gray>none</>');
        $this->components->twoColumnDetail('Last deployment', $last === null
            ? '<fg=gray>no local history</>'
            : sprintf('%s — %s (%s, %s)', $last->finishedAt->format('Y-m-d H:i:s'), $last->status, Duration::format($last->duration), $last->user));

        if ($status->lock !== null) {
            $this->components->twoColumnDetail('<fg=yellow>Lock</>', sprintf('held by %s', (string) ($status->lock['owner'] ?? 'unknown')));
        }

        if ($status->connectionError !== null) {
            $this->newLine();
            $this->components->error('Could not connect: '.$status->connectionError);

            return self::FAILURE;
        }

        if ($status->releases !== []) {
            $this->newLine();
            $this->table(['Release', 'Status', 'Commit', 'Created', 'Active'], array_map(fn ($release): array => [
                $release->id,
                $release->status->value,
                $release->commit !== null ? substr($release->commit, 0, 12) : '',
                $release->createdAt->format('Y-m-d H:i:s'),
                $release->id === $status->activeRelease ? 'yes' : '',
            ], array_slice($status->releases, 0, 10)));
        }

        $this->newLine();
        $this->line('<options=bold>Capabilities</>');

        foreach (DeploymentCapability::cases() as $capability) {
            if (! array_key_exists($capability->value, $status->capabilities->toArray())) {
                continue;
            }

            $state = $status->capabilities->toArray()[$capability->value];
            $this->components->twoColumnDetail($capability->label(), match ($state) {
                true => '<fg=green>yes</>',
                false => '<fg=yellow>no</>',
                null => '<fg=gray>unknown</>',
            });
        }

        return self::SUCCESS;
    }
}
