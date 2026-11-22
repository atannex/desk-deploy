<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Checks;

use Atannex\DeskDeploy\Contracts\PreflightCheck;
use Illuminate\Contracts\Container\Container;

/**
 * Runs the diagnostic checks shared by preflight and deploy:doctor.
 */
class PreflightManager
{
    /** @var list<class-string<PreflightCheck>> */
    private array $checks = [
        PhpVersionCheck::class,
        LaravelVersionCheck::class,
        ExtensionCheck::class,
        LocalToolsCheck::class,
        ConnectionCheck::class,
        CapabilityCheck::class,
        DirectoryCheck::class,
        PermissionsCheck::class,
        DiskSpaceCheck::class,
        SharedEnvironmentCheck::class,
        GitRepositoryCheck::class,
    ];

    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * @param  class-string<PreflightCheck>  $check
     */
    public function add(string $check): void
    {
        $this->checks[] = $check;
    }

    /**
     * @return list<CheckResult>
     */
    public function run(DiagnosticContext $context): array
    {
        $results = [];

        foreach ($this->checks as $class) {
            /** @var PreflightCheck $check */
            $check = $this->container->make($class);

            try {
                $result = $check->run($context);
            } catch (\Throwable $exception) {
                $result = CheckResult::fail($check->name(), $exception->getMessage());
            }

            if ($result !== null) {
                $results[] = $result;
            }
        }

        return $results;
    }
}
