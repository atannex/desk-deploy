<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Fixtures;

use Symfony\Component\Process\Process;

/**
 * A minimal, disposable Laravel-shaped application. Its "artisan" script
 * records every invocation in artisan.log next to itself so tests can assert
 * which remote commands really ran.
 */
final class FixtureApplication
{
    public string $target = '';

    private function __construct(public readonly string $path) {}

    public static function create(string $path): self
    {
        $files = [
            'artisan' => <<<'PHP'
                #!/usr/bin/env php
                <?php
                $args = array_slice($argv, 1);
                file_put_contents(__DIR__.'/artisan.log', implode(' ', $args).PHP_EOL, FILE_APPEND);
                if (getenv('FIXTURE_ARTISAN_FAIL') !== false && str_contains(implode(' ', $args), getenv('FIXTURE_ARTISAN_FAIL'))) {
                    fwrite(STDERR, "simulated failure\n");
                    exit(1);
                }
                if (($args[0] ?? '') === '--version') {
                    echo "Laravel Framework 13.0.0\n";
                }
                if (($args[0] ?? '') === 'down') {
                    @mkdir(__DIR__.'/storage/framework', 0755, true);
                    file_put_contents(__DIR__.'/storage/framework/down', '{}');
                }
                if (($args[0] ?? '') === 'up') {
                    @unlink(__DIR__.'/storage/framework/down');
                }
                exit(0);
                PHP,
            'composer.json' => '{"name":"fixture/app","require":{"php":"^8.3"}}',
            'composer.lock' => '{"packages":[]}',
            'bootstrap/app.php' => "<?php\nreturn null;\n",
            'vendor/autoload.php' => "<?php\n// fixture autoloader\n",
            'app/Models/User.php' => "<?php\nnamespace App\\Models;\nclass User {}\n",
            'routes/web.php' => "<?php\n",
            'public/index.php' => "<?php\nrequire __DIR__.'/../vendor/autoload.php';\n\$app = require_once __DIR__.'/../bootstrap/app.php';\n",
            'public/build/app.js' => 'console.log("app");',
            '.env' => "APP_KEY=base64:local-development-secret\nDB_PASSWORD=local-db-password\n",
            '.env.production' => "APP_ENV=production\nAPP_KEY=base64:production-secret\n",
            '.env.example' => "APP_ENV=local\n",
            'tests/ExampleTest.php' => "<?php\n",
            'node_modules/pkg/index.js' => 'module.exports = 1;',
            'storage/logs/laravel.log' => 'local log line',
            'storage/framework/views/.gitignore' => "*\n!.gitignore\n",
            'storage/app/public/.gitignore' => "*\n!.gitignore\n",
            'storage/app/public/local-upload.jpg' => 'local upload',
            'bootstrap/cache/config.php' => "<?php return ['cached' => true];\n",
            '.git/HEAD' => "ref: refs/heads/main\n",
        ];

        foreach ($files as $relative => $contents) {
            $file = $path.'/'.$relative;
            @mkdir(dirname($file), 0755, true);
            file_put_contents($file, $contents);
        }

        chmod($path.'/artisan', 0755);

        // A symlink that must never be deployed.
        @symlink($path.'/storage/app/public', $path.'/public/storage');

        return new self($path);
    }

    /**
     * A stand-in for composer: "install" creates vendor/autoload.php in the
     * working directory and records its arguments.
     */
    public function fakeComposer(): string
    {
        $path = $this->path.'/../fake-composer-'.basename($this->path);
        file_put_contents($path, <<<'SH'
            #!/bin/sh
            if [ "$1" = "--version" ]; then echo "Composer version 2.8.0"; exit 0; fi
            echo "$@" >> composer.log
            if [ "$1" = "install" ]; then mkdir -p vendor && echo "<?php // built" > vendor/autoload.php; fi
            exit 0
            SH);
        chmod($path, 0755);

        return (string) realpath($path);
    }

    /**
     * Turns the fixture into a Git repository with one commit and returns the commit hash.
     */
    public function initGit(): string
    {
        @unlink($this->path.'/.git/HEAD');
        @rmdir($this->path.'/.git');
        file_put_contents($this->path.'/.gitignore', "/vendor\n/node_modules\n.env\n/storage/logs/*.log\n/storage/app/public/*\n!/storage/app/public/.gitignore\n/public/storage\nartisan.log\n");

        foreach ([['init', '-q', '-b', 'main'], ['add', '-A'], ['-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '-q', '-m', 'initial']] as $arguments) {
            $this->git($arguments);
        }

        return trim($this->git(['rev-parse', 'HEAD']));
    }

    public function commit(string $file, string $contents): string
    {
        file_put_contents($this->path.'/'.$file, $contents);
        $this->git(['add', '-A']);
        $this->git(['-c', 'user.name=Test', '-c', 'user.email=test@example.com', 'commit', '-q', '-m', 'update '.$file]);

        return trim($this->git(['rev-parse', 'HEAD']));
    }

    /**
     * @param  list<string>  $arguments
     */
    private function git(array $arguments): string
    {
        $process = new Process(['git', ...$arguments], $this->path);
        $process->mustRun();

        return $process->getOutput();
    }

    /**
     * @return list<string>
     */
    public static function artisanCalls(string $directory): array
    {
        $log = $directory.'/artisan.log';

        return is_file($log) ? array_values(array_filter(explode(PHP_EOL, (string) file_get_contents($log)))) : [];
    }
}
