<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\GitHub;

final readonly class WorkflowOptions
{
    /**
     * @param  list<string>  $secrets  environment variable names provided from GitHub secrets
     * @param  array<string, string>  $variables  non-secret environment variables written as plain values
     * @param  array<string, string>  $secretDefaults  values used when a secret is not defined (e.g. the port)
     * @param  list<string>|null  $installCommand  frontend install command (null: the package manager's default)
     * @param  list<string>|null  $buildCommand  frontend build command (null: "<manager> run build")
     * @param  string|null  $strategy  the environment's deployment strategy
     */
    public function __construct(
        public string $environment,
        public WorkflowTemplate $template,
        public string $branch = 'main',
        public string $phpVersion = '8.3',
        public ?string $packageManager = null,
        public bool $runTests = false,
        public array $secrets = [],
        public array $variables = [],
        public array $secretDefaults = [],
        public ?array $installCommand = null,
        public ?array $buildCommand = null,
        public ?string $strategy = null,
    ) {}
}
