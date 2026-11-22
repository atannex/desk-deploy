<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Console;

use Atannex\DeskDeploy\Contracts\DeploymentObserver;
use Atannex\DeskDeploy\Deployment\DeploymentStage;
use Atannex\DeskDeploy\Deployment\StageResult;
use Atannex\DeskDeploy\Deployment\StageStatus;
use Atannex\DeskDeploy\Support\Duration;
use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Renders live deployment progress:
 *
 *   [6/16] Uploading files .......................... PASSED  4.2s
 */
final class ConsoleObserver implements DeploymentObserver
{
    private const WIDTH = 52;

    private ?ProgressBar $bar = null;

    private string $barLabel = '';

    public function __construct(
        private readonly Command $command,
        private readonly OutputStyle $output,
    ) {}

    public function stageStarted(DeploymentStage $stage, int $position, int $total): void
    {
        if ($this->output->isVerbose()) {
            $this->output->writeln(sprintf('<fg=gray>→ %s</>', $stage->label()));
        }
    }

    public function stageFinished(StageResult $result, int $position, int $total): void
    {
        $this->finishBar();

        $label = sprintf('[%d/%d] %s ', $position, $total, $result->stage->label());
        $dots = str_repeat('.', max(3, self::WIDTH - mb_strlen($label)));
        $color = match ($result->status) {
            StageStatus::PASSED => 'green',
            StageStatus::WARNING => 'yellow',
            StageStatus::SKIPPED => 'gray',
            StageStatus::FAILED => 'red',
        };

        $this->output->writeln(sprintf(
            '%s<fg=gray>%s</> <fg=%s;options=bold>%s</> <fg=gray>%s</>',
            $label,
            $dots,
            $color,
            $result->status->label(),
            Duration::format($result->duration),
        ));

        if ($result->message !== null && ($result->status !== StageStatus::PASSED || $this->output->isVerbose())) {
            foreach (explode("\n", $result->message) as $line) {
                $this->output->writeln(sprintf('       <fg=%s>%s</>', $result->status === StageStatus::FAILED ? 'red' : 'gray', OutputFormatter::escape($line)));
            }
        }
    }

    public function message(string $level, string $message): void
    {
        $minimum = match ($level) {
            'debug' => OutputInterface::VERBOSITY_VERY_VERBOSE,
            'info' => OutputInterface::VERBOSITY_VERBOSE,
            default => OutputInterface::VERBOSITY_NORMAL,
        };

        if ($this->output->getVerbosity() < $minimum || ($level === 'warning' && ! $this->output->isVerbose())) {
            return;
        }

        $this->finishBar();
        $prefix = match ($level) {
            'error' => '<fg=red>  ✖ </>',
            'warning' => '<fg=yellow>  ! </>',
            default => '<fg=gray>    </>',
        };

        $this->output->writeln($prefix.'<fg=gray>'.OutputFormatter::escape($message).'</>');
    }

    public function progress(string $label, int $current, int $total): void
    {
        if ($total < 2 || ! $this->output->isDecorated()) {
            return;
        }

        if ($this->bar === null || $this->barLabel !== $label) {
            $this->finishBar();
            $this->bar = $this->output->createProgressBar($total);
            $this->bar->setFormat('       %message% %current%/%max% [%bar%] %percent:3s%%');
            $this->bar->setMessage($label);
            $this->barLabel = $label;
        }

        $this->bar->setProgress($current);
    }

    public function confirm(string $question): bool
    {
        $this->finishBar();

        return $this->command->confirm($question, false);
    }

    private function finishBar(): void
    {
        if ($this->bar !== null) {
            $this->bar->clear();
            $this->bar = null;
            $this->barLabel = '';
        }
    }
}
