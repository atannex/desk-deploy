<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Builders;

enum BuildMode: string
{
    /** Copy the project to an isolated workspace and build it on this machine. */
    case LOCAL = 'local';
    /** The current checkout was already built by CI; package it as-is. */
    case CI = 'ci';
    /** Upload sources and install dependencies on the target. */
    case REMOTE = 'remote';
    /** Deploy a prebuilt artifact. */
    case ARTIFACT = 'artifact';

    public function label(): string
    {
        return match ($this) {
            self::LOCAL => 'Local',
            self::CI => 'CI (prebuilt checkout)',
            self::REMOTE => 'Remote',
            self::ARTIFACT => 'Artifact',
        };
    }
}
