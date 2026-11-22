<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Notifications;

use Atannex\DeskDeploy\Deployment\DeploymentResult;
use Atannex\DeskDeploy\Deployment\DeploymentStatus;
use Atannex\DeskDeploy\Events\DeploymentCompleted;
use Atannex\DeskDeploy\Events\DeploymentFailed;
use Atannex\DeskDeploy\Security\SecretRedactor;
use Atannex\DeskDeploy\Support\Duration;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Client\Factory;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Posts a JSON summary to notifications.webhook_url. The "text" field makes
 * the payload directly usable with Slack, Mattermost and Discord-compatible
 * incoming webhooks. Deployments and manual rollbacks (deployment.type
 * "deploy" / "rollback") are notified. A failing webhook never fails a
 * deployment.
 */
class WebhookNotifier
{
    public function __construct(
        private readonly Repository $config,
        private readonly Factory $http,
        private readonly LoggerInterface $logger,
        private readonly SecretRedactor $redactor,
    ) {}

    public function handle(DeploymentCompleted|DeploymentFailed $event): void
    {
        $url = $this->config->get('desk-deploy.notifications.webhook_url');
        $result = $event->result;

        if (! is_string($url) || $url === '' || ! in_array($this->eventName($result), (array) $this->config->get('desk-deploy.notifications.events', []), true)) {
            return;
        }

        try {
            $this->http->timeout(10)->asJson()->post($url, $this->payload($result))->throw();
        } catch (Throwable $exception) {
            // The URL itself is the credential for Slack/Discord-style webhooks.
            $this->redactor->register($url);
            $this->logger->warning('[desk-deploy] Deployment webhook notification failed: '.$this->redactor->redact($exception->getMessage()));
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(DeploymentResult $result): array
    {
        $text = sprintf(
            '%s %s: %s%s (%s)',
            $result->successful() ? '✅' : '❌',
            $result->environment,
            $this->label($result),
            $result->releaseId !== null ? ' — release '.$result->releaseId : '',
            Duration::format($result->duration()),
        );

        $error = $result->error === null ? null : $this->redactor->redact($result->error);

        if ($error !== null) {
            $text .= "\n".$error;
        }

        return [
            'text' => $text,
            'content' => $text,
            'deployment' => [
                'id' => $result->id,
                'type' => $result->type,
                'environment' => $result->environment,
                'status' => $result->status->value,
                'release' => $result->releaseId,
                'previous_release' => $result->previousReleaseId,
                'commit' => $result->commit,
                'duration' => round($result->duration(), 1),
                'warnings' => array_map($this->redactor->redact(...), $result->warnings),
                'manual_actions' => array_values(array_map($this->redactor->redact(...), array_filter(array_map(static fn ($s) => $s->manualAction, $result->skipped)))),
                'error' => $error,
            ],
        ];
    }

    /**
     * The notifications.events name of a result. A manual rollback (type
     * "rollback") that succeeded is "rolled_back", like an automatic one;
     * a failed manual rollback is "failed".
     */
    private function eventName(DeploymentResult $result): string
    {
        if ($result->type === 'rollback') {
            return $result->successful() ? 'rolled_back' : 'failed';
        }

        return match ($result->status) {
            DeploymentStatus::ROLLED_BACK => 'rolled_back',
            DeploymentStatus::SUCCEEDED, DeploymentStatus::COMPLETED_WITH_WARNINGS => 'completed',
            default => 'failed',
        };
    }

    private function label(DeploymentResult $result): string
    {
        if ($result->type !== 'rollback') {
            return $result->status->label();
        }

        return match ($result->status) {
            DeploymentStatus::SUCCEEDED => 'Rollback successful',
            DeploymentStatus::COMPLETED_WITH_WARNINGS => 'Rollback completed with warnings',
            DeploymentStatus::CANCELLED => 'Rollback cancelled',
            default => 'Rollback failed',
        };
    }
}
