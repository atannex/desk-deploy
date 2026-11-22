<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Exceptions\UnsafeCommandException;
use Atannex\DeskDeploy\Process\RemoteCommand;
use Atannex\DeskDeploy\Security\CommandValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommandValidatorTest extends TestCase
{
    public function test_tokenizes_with_quotes(): void
    {
        $validator = new CommandValidator;

        $this->assertSame(['php', 'artisan', 'queue:restart'], $validator->arguments('php artisan queue:restart'));
        $this->assertSame(['echo', 'a b', 'c "d"', '$HOME;'], $validator->tokenize('echo "a b" \'c "d"\' "$HOME;"'));
        $this->assertSame(['x', ''], $validator->tokenize('x ""'));
        $this->assertSame(['npm', 'run', 'build'], $validator->arguments(['npm', 'run', 'build']));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function shellSyntax(): array
    {
        return [
            'chaining' => ['php artisan up; rm -rf /'],
            'and' => ['true && rm -rf /'],
            'pipe' => ['cat x | sh'],
            'substitution' => ['echo $(id)'],
            'backticks' => ['echo `id`'],
            'redirect' => ['echo x > /etc/passwd'],
            'variable' => ['echo $HOME'],
            'newline' => ["echo a\nrm -rf /"],
            'unterminated' => ['echo "open'],
        ];
    }

    #[DataProvider('shellSyntax')]
    public function test_rejects_shell_syntax(string $command): void
    {
        $this->expectException(UnsafeCommandException::class);
        (new CommandValidator)->tokenize($command);
    }

    public function test_validates_executables_and_artisan_commands(): void
    {
        $validator = new CommandValidator;

        $validator->assertExecutable('/opt/cpanel/ea-php83/root/usr/bin/php');
        $this->assertSame(['migrate', '--force'], $validator->artisan('php artisan migrate --force'));
        $this->assertSame(['migrate', '--force'], $validator->artisan('artisan migrate --force'));
        $this->assertSame(['optimize'], $validator->artisan(['optimize']));

        foreach (['../bin/php', 'php;id', ''] as $bad) {
            try {
                $validator->assertExecutable($bad);
                $this->fail($bad);
            } catch (UnsafeCommandException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(UnsafeCommandException::class);
        $validator->artisan('--force');
    }

    public function test_remote_commands_are_quoted_for_posix_shells(): void
    {
        $command = RemoteCommand::make(['php', 'artisan', 'x', "it's", 'a b', '$(id)'], '/srv/my app', ['DESK_DEPLOY_ID' => 'abc']);

        $this->assertSame("cd '/srv/my app' && export DESK_DEPLOY_ID=abc && php artisan x 'it'\\''s' 'a b' '$(id)'", $command->toShellString());

        $this->expectException(UnsafeCommandException::class);
        RemoteCommand::make(['true'], null, ['BAD-NAME' => 'x']);
    }
}
