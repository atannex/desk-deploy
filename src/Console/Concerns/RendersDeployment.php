<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console\Concerns;

use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Deployment\DeploymentResult;
use Atannex\DeskDeploy\Deployment\DeploymentStatus;
use Atannex\DeskDeploy\Support\Duration;
use Atannex\DeskDeploy\Transfers\LocalFile;
use Illuminate\Console\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;

/**
 * @mixin Command
 */
trait RendersDeployment
{
    protected function header(string $title, EnvironmentConfiguration $environment, ?string $build = null): void
    {
        $this->newLine();
        $this->line('<options=bold>'.$title.'</>');
        $this->line('<fg=gray>'.str_repeat('─', 52).'</>');
        $this->newLine();
        $this->line(sprintf('Environment: <options=bold>%s</>', $environment->name));
        $this->line(sprintf('Driver:      %s', strtoupper($environment->driver())));
        $this->line(sprintf('Strategy:    %s', ucfirst(str_replace('_', '-', $environment->strategy()))));

        if ($build !== null) {
            $this->line(sprintf('Build:       %s', ucfirst($build)));
        }

        $this->newLine();
    }

    protected function summary(DeploymentResult $result): void
    {
        $this->newLine();
        $color = match ($result->status) {
            DeploymentStatus::SUCCEEDED, DeploymentStatus::DRY_RUN => 'green',
            DeploymentStatus::COMPLETED_WITH_WARNINGS => 'yellow',
            default => 'red',
        };

        $this->line(sprintf('<fg=%s;options=bold>%s</>', $color, strtoupper($result->status->label($result->type))));
        $this->newLine();

        if ($result->releaseId !== null) {
            $this->line('Release:          '.$result->releaseId);
        }

        if ($result->previousReleaseId !== null) {
            $this->line('Previous release: '.$result->previousReleaseId);
        }

        if ($result->rolledBackTo !== null) {
            $this->line('<fg=yellow>Rolled back to:   '.$result->rolledBackTo.'</>');
        }

        if ($result->commit !== null) {
            $this->line('Commit:           '.substr($result->commit, 0, 12));
        }

        $this->line('Duration:         '.Duration::format($result->duration()));

        if ($result->error !== null) {
            $this->newLine();
            $this->line('<fg=red>'.OutputFormatter::escape($result->error).'</>');
        }

        if ($result->skipped !== []) {
            $this->newLine();
            $this->line('<fg=yellow;options=bold>Not executed:</>');

            foreach ($result->skipped as $skipped) {
                $this->line(sprintf('  - %s (%s)', $skipped->operation, $skipped->reason));
            }

            $actions = array_values(array_unique(array_filter(array_map(static fn ($s) => $s->manualAction, $result->skipped))));

            if ($actions !== []) {
                $this->newLine();
                $this->line('<fg=yellow;options=bold>Required manual actions:</>');

                foreach ($actions as $action) {
                    $this->line('  - '.OutputFormatter::escape((string) $action));
                }
            }
        }

        if ($result->warnings !== []) {
            $this->newLine();
            $this->line('<fg=yellow;options=bold>Warnings:</>');

            foreach (array_unique($result->warnings) as $warning) {
                $this->line('  - '.OutputFormatter::escape($warning));
            }
        }

        $this->newLine();
    }

    protected function renderPlan(DeploymentResult $result): void
    {
        $plan = $result->plan;

        if ($plan === null) {
            return;
        }

        $this->newLine();
        $this->line('<options=bold>Transfer plan</>');
        $this->table(['', 'Files'], [
            ['Upload (new)', count($plan->uploads)],
            ['Replace (changed)', count($plan->replacements)],
            ['Delete (removed, explicitly enabled)', count($plan->deletions)],
            ['Unchanged', $plan->unchanged],
            ['Excluded', count($plan->excluded)],
            ['Protected (never written)', count($plan->protected)],
            ['Symbolic links skipped', count($plan->symlinks)],
            ['Total deployable files', $plan->totalFiles()],
            ['Estimated transfer size', Duration::bytes($plan->transferBytes())],
        ]);

        if ($this->output->isVerbose()) {
            foreach (['Upload' => $plan->uploads, 'Replace' => $plan->replacements] as $label => $files) {
                foreach (array_slice($files, 0, 200) as $file) {
                    /** @var LocalFile $file */
                    $this->line(sprintf('  <fg=green>%s</> %s', $label, $file->path));
                }
            }

            foreach ($plan->deletions as $path) {
                $this->line('  <fg=red>Delete</> '.$path);
            }

            foreach (array_slice($plan->excluded, 0, 200) as $path) {
                $this->line('  <fg=gray>Exclude '.$path.'</>');
            }
        }
    }
}
