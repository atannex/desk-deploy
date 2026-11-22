<?php

declare(strict_types=1);

namespace Atannex\DeskDeploy\Transfers;

/**
 * Matches relative paths against .gitignore-style exclusion and re-inclusion
 * patterns.
 *
 *  - "/name"   anchors the pattern to the root
 *  - "a/b"     a pattern containing a slash is anchored as well
 *  - "name"    without slash matches at any depth
 *  - "dir/"    matches directories only (and therefore everything below them)
 *  - "*", "?", "[abc]" match within one path segment, "**" across segments
 *
 * A path is excluded when it (or one of its parent directories) matches an
 * exclude pattern and the path itself does not match an include pattern.
 * "Forced" patterns exclude regardless of include patterns (used for
 * internal directories such as Desk Deploy's own build workspaces).
 */
final class ExclusionMatcher
{
    public const ENVIRONMENT_FILE = '#(^|/)\.env(\.(?!example$)[^/]*)?$#';

    /** @var list<array{regex: string, directoryOnly: bool, prefix: string|null}> */
    private array $excludes;

    /** @var list<array{regex: string, directoryOnly: bool, prefix: string|null}> */
    private array $includes;

    /** @var list<array{regex: string, directoryOnly: bool, prefix: string|null}> */
    private array $forced;

    /**
     * @param  list<string>  $exclude
     * @param  list<string>  $include
     * @param  list<string>  $forced
     * @param  bool  $excludeEnvironmentFiles  always exclude .env / .env.* at any depth (except .env.example), regardless of the patterns
     */
    public function __construct(array $exclude, array $include = [], array $forced = [], private readonly bool $excludeEnvironmentFiles = false)
    {
        $this->excludes = array_values(array_filter(array_map($this->compile(...), $exclude)));
        $this->includes = array_values(array_filter(array_map($this->compile(...), $include)));
        $this->forced = array_values(array_filter(array_map($this->compile(...), $forced)));
    }

    public function isExcluded(string $path, bool $isDirectory = false): bool
    {
        $path = trim($path, '/');

        if ($path === '') {
            return false;
        }

        if ($this->matchesAny($this->forced, $path, $isDirectory, true)) {
            return true;
        }

        if ($this->excludeEnvironmentFiles && ! $isDirectory && self::isEnvironmentFile($path)) {
            return true;
        }

        if ($this->matchesAny($this->includes, $path, $isDirectory, false)) {
            return false;
        }

        return $this->matchesAny($this->excludes, $path, $isDirectory, true);
    }

    /**
     * Environment files at any depth (.env, .env.production, config/.env, ...).
     * Same rule as the artifact verifier; .env.example is a template, not a secret.
     */
    public static function isEnvironmentFile(string $path): bool
    {
        return preg_match(self::ENVIRONMENT_FILE, trim($path, '/')) === 1;
    }

    /**
     * Whether a directory can be skipped entirely during traversal: it is
     * excluded and no include pattern could match anything beneath it.
     */
    public function canPrune(string $directory): bool
    {
        $directory = trim($directory, '/');

        if ($this->matchesAny($this->forced, $directory, true, true)) {
            return true;
        }

        if (! $this->isExcluded($directory, true)) {
            return false;
        }

        foreach ($this->includes as $include) {
            if ($include['prefix'] === null) {
                return false;
            }

            $prefix = $include['prefix'];

            if ($prefix === '' || str_starts_with($prefix, $directory) || str_starts_with($directory.'/', $prefix)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{regex: string, directoryOnly: bool, prefix: string|null}>  $patterns
     */
    private function matchesAny(array $patterns, string $path, bool $isDirectory, bool $checkParents): bool
    {
        $segments = explode('/', $path);
        $candidates = [];

        if ($checkParents) {
            for ($i = 1; $i < count($segments); $i++) {
                $candidates[] = [implode('/', array_slice($segments, 0, $i)), true];
            }
        }

        $candidates[] = [$path, $isDirectory];

        foreach ($patterns as $pattern) {
            foreach ($candidates as [$candidate, $candidateIsDirectory]) {
                if ($pattern['directoryOnly'] && ! $candidateIsDirectory) {
                    continue;
                }

                if (preg_match($pattern['regex'], $candidate) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @return array{regex: string, directoryOnly: bool, prefix: string|null}|null
     */
    private function compile(string $pattern): ?array
    {
        $pattern = trim($pattern);

        if ($pattern === '' || str_starts_with($pattern, '#')) {
            return null;
        }

        $directoryOnly = str_ends_with($pattern, '/');
        $pattern = rtrim($pattern, '/');
        $anchored = str_starts_with($pattern, '/') || str_contains(ltrim($pattern, '/'), '/');
        $pattern = ltrim($pattern, '/');

        if ($pattern === '') {
            return null;
        }

        $regex = $this->globToRegex($pattern);
        $regex = $anchored ? '#^'.$regex.'$#' : '#(^|/)'.$regex.'$#';

        // Literal leading directories, used to decide whether traversal can be pruned.
        $prefix = null;

        if ($anchored) {
            $literal = preg_split('/[*?\[]/', $pattern)[0] ?? '';
            if (! str_contains($pattern, '/')) {
                // Root-level pattern: it can only match entries directly in the root.
                $prefix = $literal;
            } else {
                $prefix = str_contains($literal, '/') ? substr($literal, 0, (int) strrpos($literal, '/') + 1) : '';
            }
        }

        return ['regex' => $regex, 'directoryOnly' => $directoryOnly, 'prefix' => $prefix];
    }

    private function globToRegex(string $glob): string
    {
        $regex = '';
        $length = strlen($glob);

        for ($i = 0; $i < $length; $i++) {
            $char = $glob[$i];

            if ($char === '*') {
                if (($glob[$i + 1] ?? '') === '*') {
                    $i++;

                    if (($glob[$i + 1] ?? '') === '/') {
                        $i++;
                        $regex .= '(?:.*/)?';
                    } else {
                        $regex .= '.*';
                    }
                } else {
                    $regex .= '[^/]*';
                }
            } elseif ($char === '?') {
                $regex .= '[^/]';
            } elseif ($char === '[') {
                $end = strpos($glob, ']', $i + 1);

                if ($end === false) {
                    $regex .= '\[';
                } else {
                    $class = substr($glob, $i + 1, $end - $i - 1);
                    $class = str_starts_with($class, '!') ? '^'.substr($class, 1) : $class;
                    $regex .= '['.str_replace(['#', '\\'], ['\#', '\\\\'], $class).']';
                    $i = $end;
                }
            } else {
                $regex .= preg_quote($char, '#');
            }
        }

        return $regex;
    }
}
