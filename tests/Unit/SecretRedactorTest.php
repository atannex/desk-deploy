<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Security\SecretRedactor;
use PHPUnit\Framework\TestCase;

final class SecretRedactorTest extends TestCase
{
    public function test_registered_secrets_are_masked(): void
    {
        $redactor = new SecretRedactor;
        $redactor->register('hunter22', null, 'ab');

        $this->assertSame('login with ******** failed', $redactor->redact('login with hunter22 failed'));
        // Very short values are not registered to avoid corrupting output.
        $this->assertSame('ab cd', $redactor->redact('ab cd'));
    }

    public function test_sensitive_config_values_are_registered(): void
    {
        $redactor = new SecretRedactor;
        $redactor->registerFromConfig(['connection' => ['host' => 'example.com', 'password' => 'p@ssw0rd!', 'passphrase' => 'key-phrase']]);

        $this->assertSame('example.com ******** ********', $redactor->redact('example.com p@ssw0rd! key-phrase'));
    }

    public function test_generic_patterns_are_masked(): void
    {
        $redactor = new SecretRedactor;

        $this->assertSame('git clone https://deploy:********@github.com/x.git', $redactor->redact('git clone https://deploy:tok3n@github.com/x.git'));
        $this->assertSame('DB_PASSWORD=******** APP=1', $redactor->redact('DB_PASSWORD=secret123 APP=1'));
        $this->assertSame('--api-key=********', $redactor->redact('--api-key=abcdef'));
        $this->assertSame('{"token": ********}', $redactor->redact('{"token": "xyz"}'));
        $this->assertSame('key: [REDACTED PRIVATE KEY] end', $redactor->redact("key: -----BEGIN OPENSSH PRIVATE KEY-----\nAAAA\n-----END OPENSSH PRIVATE KEY----- end"));
    }

    public function test_private_key_lines_are_masked_individually(): void
    {
        $redactor = new SecretRedactor;
        $redactor->register("-----BEGIN KEY-----\nb3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQ\n-----END KEY-----");

        $this->assertStringNotContainsString('b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQ', $redactor->redact('debug: b3BlbnNzaC1rZXktdjEAAAAABG5vbmUAAAAEbm9uZQ'));
    }

    public function test_arrays_are_redacted_by_key_and_value(): void
    {
        $redactor = new SecretRedactor;

        $this->assertSame(
            ['password' => '********', 'nested' => ['private_key' => '********', 'message' => 'url https://u:********@h'], 'port' => 22],
            $redactor->redactArray(['password' => 'x', 'nested' => ['private_key' => '/k', 'message' => 'url https://u:p@h'], 'port' => 22]),
        );
    }
}
