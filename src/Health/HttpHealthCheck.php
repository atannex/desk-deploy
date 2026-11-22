<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Health;

use Atannex\DeskDeploy\Checks\CheckResult;
use Atannex\DeskDeploy\Configuration\EnvironmentConfiguration;
use Atannex\DeskDeploy\Contracts\HealthCheckInterface;
use Atannex\DeskDeploy\Deployment\DeploymentContext;
use Illuminate\Http\Client\Factory;
use Throwable;

/**
 * Requests the application over HTTP and checks the status code and,
 * optionally, the response body. Retries with a fixed interval so that
 * warm-up (opcache, first boot) does not fail a healthy release.
 */
class HttpHealthCheck implements HealthCheckInterface
{
    public function __construct(
        private readonly Factory $http,
    ) {}

    public function name(): string
    {
        return 'HTTP';
    }

    public function applies(DeploymentContext $context): bool
    {
        return $this->url($context->environment) !== null;
    }

    public function url(EnvironmentConfiguration $environment): ?string
    {
        $url = $environment->string('health_check.url');

        if ($url === null) {
            return null;
        }

        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        $base = $environment->url();

        return $base === null ? null : rtrim($base, '/').'/'.ltrim($url, '/');
    }

    public function check(DeploymentContext $context): CheckResult
    {
        $environment = $context->environment;
        $url = (string) $this->url($environment);
        $expectedStatus = $environment->integer('health_check.expected_status', 200);
        $expectedContent = $environment->string('health_check.expected_content');
        $attempts = max(1, $environment->integer('health_check.retries', 3));
        $interval = max(0, $environment->integer('health_check.interval', 5));
        $problem = 'no response';

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = $this->http
                    ->timeout(max(1, $environment->integer('health_check.timeout', 10)))
                    ->withOptions(['verify' => $environment->boolean('health_check.verify_ssl', true), 'allow_redirects' => false])
                    ->withHeaders(['User-Agent' => 'DeskDeploy-HealthCheck/1.0', 'Cache-Control' => 'no-cache'])
                    ->get($url);

                if ($response->status() !== $expectedStatus) {
                    $problem = sprintf('HTTP %d (expected %d)', $response->status(), $expectedStatus);
                } elseif ($expectedContent !== null && ! str_contains($response->body(), $expectedContent)) {
                    $problem = sprintf('response does not contain "%s"', $expectedContent);
                } else {
                    return CheckResult::pass($this->name(), sprintf('%s responded with HTTP %d', $url, $response->status()));
                }
            } catch (Throwable $exception) {
                $problem = $exception->getMessage();
            }

            $context->logger->warning(sprintf('Health check attempt %d/%d failed: %s', $attempt, $attempts, $problem));

            if ($attempt < $attempts && $interval > 0) {
                sleep($interval);
            }
        }

        return CheckResult::fail($this->name(), sprintf('%s failed after %d attempt(s): %s', $url, $attempts, $problem));
    }
}
