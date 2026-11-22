<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Capabilities;

/**
 * The capabilities detected on (or configured for) a deployment target.
 *
 * A capability is either available, unavailable (with a reason) or unknown
 * (for example when a write probe was skipped during a dry run).
 */
final class CapabilityReport
{
    /** @var array<string, bool|null> */
    private array $states = [];

    /** @var array<string, string> */
    private array $notes = [];

    public function set(DeploymentCapability $capability, ?bool $available, ?string $note = null): self
    {
        $this->states[$capability->value] = $available;

        if ($note !== null) {
            $this->notes[$capability->value] = $note;
        } else {
            unset($this->notes[$capability->value]);
        }

        return $this;
    }

    public function has(DeploymentCapability $capability): bool
    {
        return ($this->states[$capability->value] ?? false) === true;
    }

    public function isKnown(DeploymentCapability $capability): bool
    {
        return array_key_exists($capability->value, $this->states) && $this->states[$capability->value] !== null;
    }

    public function note(DeploymentCapability $capability): ?string
    {
        return $this->notes[$capability->value] ?? null;
    }

    /**
     * @param  list<DeploymentCapability>  $capabilities
     * @return list<DeploymentCapability>
     */
    public function missing(array $capabilities): array
    {
        return array_values(array_filter($capabilities, fn (DeploymentCapability $c): bool => ! $this->has($c)));
    }

    /**
     * @return array<string, bool|null>
     */
    public function toArray(): array
    {
        $states = [];

        foreach (DeploymentCapability::cases() as $capability) {
            if (array_key_exists($capability->value, $this->states)) {
                $states[$capability->value] = $this->states[$capability->value];
            }
        }

        return $states;
    }

    /**
     * @param  array<string, bool|null>  $states
     */
    public static function fromArray(array $states): self
    {
        $report = new self;

        foreach ($states as $key => $value) {
            $capability = DeploymentCapability::tryFrom($key);

            if ($capability !== null) {
                $report->set($capability, $value);
            }
        }

        return $report;
    }
}
