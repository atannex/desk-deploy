<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console;

use Atannex\DeskDeploy\Builders\BuildManager;
use Atannex\DeskDeploy\Capabilities\CapabilityDetector;
use Atannex\DeskDeploy\Capabilities\CapabilityReport;
use Atannex\DeskDeploy\Capabilities\DeploymentCapability;
use Atannex\DeskDeploy\Checks\CheckResult;
use Atannex\DeskDeploy\Checks\CheckStatus;
use Atannex\DeskDeploy\Checks\DiagnosticContext;
use Atannex\DeskDeploy\Checks\PreflightManager;
use Atannex\DeskDeploy\Configuration\ConfigurationRepository;
use Atannex\DeskDeploy\Configuration\ConfigurationValidator;
use Atannex\DeskDeploy\Contracts\ConnectionInterface;
use Atannex\DeskDeploy\Drivers\DriverManager;
use Atannex\DeskDeploy\Exceptions\DeploymentException;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Strategies\StrategyManager;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Throwable;

class DoctorCommand extends Command
{
    protected $signature = 'deploy:doctor {environment? : The environment to diagnose}';

    protected $description = 'Diagnose the local machine, the configuration and the deployment target';

    /** @var list<string> */
    protected $aliases = ['desk-deploy:doctor'];

    public function handle(
        ConfigurationRepository $configuration,
        ConfigurationValidator $validator,
        DriverManager $drivers,
        StrategyManager $strategies,
        CapabilityDetector $detector,
        PreflightManager $preflight,
        BuildManager $builds,
        SecretRedactor $redactor,
    ): int {
        $name = is_string($this->argument('environment')) ? $this->argument('environment') : null;

        try {
            $environment = $configuration->environment($name);
        } catch (DeploymentException $exception) {
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->line(sprintf('<options=bold>DESK DEPLOY DOCTOR</> — %s', $environment->name));
        $this->line('<fg=gray>'.str_repeat('─', 52).'</>');

        $results = [];
        $validation = $validator->validate($environment);

        $results[] = $validation->passes()
            ? CheckResult::pass('Configuration', 'Valid')
            : CheckResult::fail('Configuration', implode(' ', $validation->errors));

        foreach ($validation->warnings as $warning) {
            $results[] = CheckResult::warn('Configuration', $warning);
        }

        if (! $validation->passes()) {
            $this->render($results, $redactor);

            return self::FAILURE;
        }

        $strategy = $strategies->strategy($environment->strategy());
        $connection = null;
        $connectionError = null;
        $report = new CapabilityReport;

        try {
            $connection = $drivers->driver($environment->driver())->createConnection($environment);
            $connection->connect();
            $report = $detector->detect($connection, $environment, $this->pathExists($connection, $environment->path()));
        } catch (Throwable $exception) {
            $connectionError = $redactor->redact($exception->getMessage());
        }

        try {
            $results = [...$results, ...$preflight->run(new DiagnosticContext(
                $environment,
                $strategy,
                $builds->resolveMode($environment),
                $connection,
                $connection === null ? null : $report,
                $connectionError,
                allowWrites: $connection !== null && $this->pathExists($connection, $environment->path()),
            ))];
        } finally {
            $connection?->disconnect();
        }

        $this->render($results, $redactor);

        if ($connection !== null && $connectionError === null) {
            $this->newLine();
            $this->line('<options=bold>Capabilities</>');

            foreach (DeploymentCapability::cases() as $capability) {
                $states = $report->toArray();

                if (! array_key_exists($capability->value, $states)) {
                    continue;
                }

                $note = $report->note($capability);
                $this->components->twoColumnDetail(
                    $capability->label().($note !== null && $states[$capability->value] !== true ? ' <fg=gray>('.OutputFormatter::escape($note).')</>' : ''),
                    match ($states[$capability->value]) {
                        true => '<fg=green>yes</>',
                        false => '<fg=yellow>no</>',
                        null => '<fg=gray>unknown</>',
                    },
                );
            }
        }

        $failures = count(array_filter($results, static fn (CheckResult $r): bool => $r->failed()));
        $warnings = count(array_filter($results, static fn (CheckResult $r): bool => $r->status === CheckStatus::WARN));

        $this->newLine();
        $failures === 0
            ? $this->components->info(sprintf('No blocking problems found (%d warning(s)).', $warnings))
            : $this->components->error(sprintf('%d check(s) failed, %d warning(s).', $failures, $warnings));

        return $failures === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  list<CheckResult>  $results
     */
    private function render(array $results, SecretRedactor $redactor): void
    {
        $this->newLine();

        foreach ($results as $result) {
            [$label, $color] = match ($result->status) {
                CheckStatus::PASS => ['PASS', 'green'],
                CheckStatus::WARN => ['WARN', 'yellow'],
                CheckStatus::FAIL => ['FAIL', 'red'],
            };

            $this->line(sprintf('  <fg=%s;options=bold>%s</>  <options=bold>%s</> <fg=gray>%s</>', $color, $label, $result->name, OutputFormatter::escape($redactor->redact($result->message))));

            if ($result->hint !== null) {
                $this->line(sprintf('        <fg=gray>→ %s</>', OutputFormatter::escape($redactor->redact($result->hint))));
            }
        }
    }

    private function pathExists(ConnectionInterface $connection, string $path): bool
    {
        try {
            return $connection->isDirectory($path);
        } catch (Throwable) {
            return false;
        }
    }
}
