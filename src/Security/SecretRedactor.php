<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Security;

/**
 * Removes credentials from any text that may reach logs, exceptions,
 * terminal output or deployment history.
 *
 * Two layers are applied: exact values registered at runtime (passwords,
 * passphrases, tokens, private key material) and generic patterns that catch
 * secrets the redactor was never told about (URL credentials, key=value
 * pairs with sensitive names, PEM private key blocks).
 */
final class SecretRedactor
{
    public const MASK = '********';

    /** Values shorter than this are not registered, because masking them would corrupt ordinary output. */
    public const MIN_SECRET_LENGTH = 4;

    private const SENSITIVE_KEY = '/(pass(word|wd|phrase)?|pwd|secret|token|private[_-]?key|api[_-]?key|access[_-]?key|credential|auth)/i';

    /** private_key, ssh_private_key, ... but not private_key_passphrase. */
    private const PRIVATE_KEY_SETTING = '/private[_-]?key(?!.*(pass|pwd|secret|token))/i';

    /** @var array<string, true> */
    private array $secrets = [];

    public function register(?string ...$values): void
    {
        foreach ($values as $value) {
            if ($value === null) {
                continue;
            }

            $value = trim($value);

            if (strlen($value) < self::MIN_SECRET_LENGTH) {
                continue;
            }

            $this->secrets[$value] = true;

            // The same value as it appears in shell commands and URLs.
            foreach ([str_replace("'", "'\\''", $value), rawurlencode($value), urlencode($value)] as $form) {
                if ($form !== $value) {
                    $this->secrets[$form] = true;
                }
            }

            // Private keys may be echoed line by line by misbehaving tools.
            if (str_contains($value, "\n")) {
                foreach (preg_split('/\R/', $value) ?: [] as $line) {
                    if (strlen(trim($line)) >= 16 && ! str_starts_with(trim($line), '-----')) {
                        $this->secrets[trim($line)] = true;
                    }
                }
            }
        }
    }

    /**
     * Registers every value in a configuration array whose key looks sensitive.
     *
     * @param  array<array-key, mixed>  $config
     */
    public function registerFromConfig(array $config): void
    {
        foreach ($config as $key => $value) {
            if (is_array($value)) {
                $this->registerFromConfig($value);

                continue;
            }

            if (! is_string($value) || ! is_string($key) || ! self::isSensitiveKey($key)) {
                continue;
            }

            // A private key setting holds either key material (secret) or a
            // path to a key file (not secret, and masking it would hide which
            // file is missing). Only the material is registered; the file
            // contents are registered when the key is loaded.
            if (preg_match(self::PRIVATE_KEY_SETTING, $key) === 1 && ! self::isKeyMaterial($value)) {
                continue;
            }

            $this->register($value);
        }
    }

    /**
     * Whether a private key setting contains the key itself rather than a file path.
     */
    public static function isKeyMaterial(string $value): bool
    {
        $value = trim($value);

        return str_contains($value, '-----BEGIN')
            || str_starts_with($value, 'PuTTY-User-Key-File')
            || str_contains($value, "\n")
            || str_contains($value, "\r");
    }

    /**
     * Registers the user info of a URL (https://user:token@host): tokens
     * are often used as the user name or the password.
     */
    public function registerUrlCredentials(?string $url): void
    {
        if ($url === null || ! str_contains($url, '@') || ! str_contains($url, '://')) {
            return;
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            return;
        }

        if (isset($parts['pass'])) {
            $this->register(rawurldecode($parts['pass']));

            return;
        }

        // Without a password, only a token-like user name is a secret ("deploy" is not).
        $user = isset($parts['user']) ? rawurldecode($parts['user']) : '';

        if (strlen($user) >= 16) {
            $this->register($user);
        }
    }

    /**
     * Whether a dotenv variable name holds a secret (DB_PASSWORD, APP_KEY,
     * STRIPE_SECRET, SENTRY_DSN, ...).
     */
    public static function isSensitiveEnvironmentVariable(string $name): bool
    {
        return self::isSensitiveKey($name) || preg_match('/(^|_)(KEY|DSN|SALT)$/i', $name) === 1;
    }

    public static function isSensitiveKey(string $key): bool
    {
        return preg_match(self::SENSITIVE_KEY, $key) === 1;
    }

    public function redact(string $text): string
    {
        if ($text === '') {
            return $text;
        }

        $text = (string) preg_replace(
            '/-----BEGIN ([A-Z0-9 ]*)PRIVATE KEY-----.*?(-----END \1PRIVATE KEY-----|$)/s',
            '[REDACTED PRIVATE KEY]',
            $text,
        );

        $secrets = array_keys($this->secrets);
        usort($secrets, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        if ($secrets !== []) {
            $text = str_replace($secrets, self::MASK, $text);
        }

        // scheme://user:password@host - the password may itself contain "@",
        // so the user info ends at the last "@" before the host.
        $text = (string) preg_replace('#\b([a-z][a-z0-9+.-]*://[^:/\s@]+:)\S*?@(?=[^\s@/]*(?:[/?\#\s]|$))#i', '$1'.self::MASK.'@', $text);

        // https://<token>@github.com - access tokens used as the user name.
        $text = (string) preg_replace('#\b((?:https?|ssh|git)://)[^/\s@:]{16,}@#i', '$1'.self::MASK.'@', $text);

        // Authorization: Bearer <token>
        $text = (string) preg_replace('/\b(Authorization["\']?\s*:\s*["\']?(?:(?:Bearer|Basic|Token|Digest)\s+)?)[^\s"\',;]+/i', '$1'.self::MASK, $text);

        // --password <value>, --token <value> (space separated flags)
        $text = (string) preg_replace('/(--(?:password|passwd|passphrase|auth-token|access-token|token|secret|api-key|access-key)\s+)("[^"]*"|\'[^\']*\'|[^\s"\'-]\S*)/i', '$1'.self::MASK, $text);

        // APP_KEY=..., STRIPE_KEY=... (dotenv style, upper case names only)
        $text = (string) preg_replace('/\b([A-Z][A-Z0-9_]*_KEY)(\s*=\s*)("[^"]*"|\'[^\']*\'|[^\s,;&"\']+)/', '$1$2'.self::MASK, $text);

        // phpdotenv parse errors quote the offending value.
        $text = (string) preg_replace('/(Encountered (?:unexpected whitespace|an unexpected escape sequence|a missing closing quote|an invalid name|an invalid value) at )\[.*?\](?=\.?(?:\s|$))/s', '$1['.self::MASK.']', $text);

        // password=..., --token=..., "secret": "..."
        return (string) preg_replace(
            '/\b([\w-]*(?:password|passwd|passphrase|secret|token|api[_-]?key|access[_-]?key)[\w-]*)(["\']?\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s,;&"\']+)/i',
            '$1$2'.self::MASK,
            $text,
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    public function redactArray(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key) && (is_string($value) || is_int($value)) && $value !== '') {
                $data[$key] = self::MASK;
            } elseif (is_array($value)) {
                $data[$key] = $this->redactArray($value);
            } elseif (is_string($value)) {
                $data[$key] = $this->redact($value);
            }
        }

        return $data;
    }
}
