<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console;

use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Contracts\DeploymentRepository;
use Atannex\DeskDeploy\Support\Duration;
use Illuminate\Console\Command;

class HistoryCommand extends Command
{
    protected $signature = 'deploy:history
        {environment? : The environment}
        {--limit=20 : Number of entries}
        {--id= : Show the details of one deployment}
        {--json : Output JSON}';

    protected $description = 'Show the deployment history recorded on this machine';

    /** @var list<string> */
    protected $aliases = ['desk-deploy:history'];

    public function handle(DeploymentRepository $history, ConfigurationRepository $configuration): int
    {
        $environment = is_string($this->argument('environment')) ? $this->argument('environment') : $configuration->defaultEnvironment();
        $records = $history->forEnvironment($environment, max(1, (int) $this->option('limit')));
        $id = $this->option('id');

        if (is_string($id) && $id !== '') {
            $record = $history->forEnvironment($environment, PHP_INT_MAX);
            $record = array_values(array_filter($record, static fn ($r): bool => $r->id === $id))[0] ?? null;

            if ($record === null) {
                $this->components->error(sprintf('Deployment [%s] was not found in the history of [%s].', $id, $environment));

                return self::FAILURE;
            }

            $this->line((string) json_encode($record->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode(array_map(static fn ($r): array => $r->toArray(), $records), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($records === []) {
            $this->components->info(sprintf('No deployments of [%s] are recorded on this machine.', $environment));

            return self::SUCCESS;
        }

        $this->table(
            ['Finished', 'Type', 'Status', 'Release', 'Commit', 'Duration', 'By', 'ID'],
            array_map(static fn ($r): array => [
                $r->finishedAt->format('Y-m-d H:i:s'),
                $r->type,
                $r->status,
                $r->releaseId ?? '',
                $r->commit !== null ? substr($r->commit, 0, 10) : '',
                Duration::format($r->duration),
                $r->user,
                $r->id,
            ], $records),
        );

        return self::SUCCESS;
    }
}
