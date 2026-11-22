<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\GitHub;

enum WorkflowTemplate: string
{
    case SSH = 'ssh';
    case SFTP = 'sftp';
    case ARTIFACT = 'artifact';
    case GIT = 'git';

    public function file(): string
    {
        return dirname(__DIR__, 2).'/resources/workflows/github-'.$this->value.'.yml';
    }

    public function description(): string
    {
        return match ($this) {
            self::SSH => 'Build in CI, deploy over SSH',
            self::SFTP => 'Build in CI, deploy over SFTP/FTPS (shared hosting)',
            self::ARTIFACT => 'Build a checksummed artifact, then deploy it in a separate job',
            self::GIT => 'Deploy the pushed commit with the git strategy (dependencies are installed on the server)',
        };
    }

    /**
     * Templates that build the application on the runner (everything but git).
     *
     * @return list<self>
     */
    public static function buildTemplates(): array
    {
        return [self::SSH, self::SFTP, self::ARTIFACT];
    }
}
