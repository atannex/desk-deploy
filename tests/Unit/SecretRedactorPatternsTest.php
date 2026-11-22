<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Tests\Unit;

use Atannex\DeskDeploy\Security\SecretRedactor;
use PHPUnit\Framework\TestCase;

final class SecretRedactorPatternsTest extends TestCase
{
    public function test_tokens_used_as_url_usernames_are_masked(): void
    {
        $redactor = new SecretRedactor;

        $this->assertSame('git clone https://********@github.com/acme/app.git', $redactor->redact('git clone https://ghp_abcdefghijklmnop1234@github.com/acme/app.git'));
        // Short user names are ordinary logins, not tokens.
        $this->assertSame('ssh://deploy@example.com', $redactor->redact('ssh://deploy@example.com'));
    }

    public function test_passwords_containing_an_at_sign_are_fully_masked(): void
    {
        $redactor = new SecretRedactor;

        $this->assertSame('https://user:********@host.example/path@x', $redactor->redact('https://user:p@ss@host.example/path@x'));
    }

    public function test_headers_flags_and_key_assignments_are_masked(): void
    {
        $redactor = new SecretRedactor;

        $this->assertSame('Authorization: Bearer ********', $redactor->redact('Authorization: Bearer eyJhbGciOiJIUzI1NiJ9.e30.abc'));
        $this->assertSame('authorization: Basic ********', $redactor->redact('authorization: Basic dXNlcjpwYXNz'));
        $this->assertSame('mysql --password ******** -h db', $redactor->redact('mysql --password s3cretvalue -h db'));
        $this->assertSame('cli --auth-token ******** --token ********', $redactor->redact('cli --auth-token abc123 --token "def 456"'));
        $this->assertSame('APP_KEY=******** STRIPE_KEY=******** APP_ENV=production', $redactor->redact('APP_KEY=base64:abcdef STRIPE_KEY=sk_live_123 APP_ENV=production'));
    }

    public function test_quoted_and_encoded_forms_of_registered_secrets_are_masked(): void
    {
        $redactor = new SecretRedactor;
        $redactor->register("it's a p@ss/word");

        $this->assertStringNotContainsString('p@ss', $redactor->redact("echo 'it'\\''s a p@ss/word'"));
        $this->assertStringNotContainsString('p%40ss', $redactor->redact('https://x/?q='.rawurlencode("it's a p@ss/word")));
        $this->assertStringNotContainsString('p%40ss', $redactor->redact('q='.urlencode("it's a p@ss/word")));
    }

    public function test_dotenv_parse_errors_do_not_reveal_values(): void
    {
        $redactor = new SecretRedactor;

        $this->assertSame(
            'Failed to parse dotenv file. Encountered unexpected whitespace at [********].',
            $redactor->redact('Failed to parse dotenv file. Encountered unexpected whitespace at [hunter2 with space].'),
        );
        $this->assertStringNotContainsString('abc"def', $redactor->redact('Failed to parse dotenv file. Encountered a missing closing quote at ["abc"def].'));
    }
}
