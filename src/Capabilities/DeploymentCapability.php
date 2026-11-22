<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Capabilities;

enum DeploymentCapability: string
{
    case REMOTE_EXECUTION = 'remote_execution';
    case FILE_TRANSFER = 'file_transfer';
    case SYMLINKS = 'symlinks';
    case COMPOSER = 'composer';
    case ARTISAN = 'artisan';
    case GIT = 'git';
    case NODE = 'node';
    case MAINTENANCE_MODE = 'maintenance_mode';
    case ATOMIC_RELEASES = 'atomic_releases';
    case FILE_PERMISSIONS = 'file_permissions';
    case STORAGE_LINK = 'storage_link';
    case HEALTH_CHECK = 'health_check';
    case ARCHIVE_EXTRACTION = 'archive_extraction';

    public function label(): string
    {
        return match ($this) {
            self::REMOTE_EXECUTION => 'Remote command execution',
            self::FILE_TRANSFER => 'File transfer',
            self::SYMLINKS => 'Symbolic links',
            self::COMPOSER => 'Composer',
            self::ARTISAN => 'PHP CLI / Artisan',
            self::GIT => 'Git',
            self::NODE => 'Node.js',
            self::MAINTENANCE_MODE => 'Maintenance mode',
            self::ATOMIC_RELEASES => 'Atomic releases',
            self::FILE_PERMISSIONS => 'File permissions',
            self::STORAGE_LINK => 'Storage link',
            self::HEALTH_CHECK => 'HTTP health check',
            self::ARCHIVE_EXTRACTION => 'Remote archive extraction (unzip)',
        };
    }
}
