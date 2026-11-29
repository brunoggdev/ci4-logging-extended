<?php

declare(strict_types=1);

namespace Brunoggdev\LoggingExtended\Auth;

/**
 * Named Bearer tokens for the Log Viewer JSON API.
 *
 * Tokens are random 256-bit values; only their SHA-256 hash is stored, in the
 * LOG_VIEWER_API_TOKENS env var as "name:sha256hex,name2:sha256hex". A fast
 * hash is fine here because the tokens are high-entropy (no brute force risk).
 */
final class ApiTokens
{
    /**
     * Returns a new random token (64 hex chars).
     */
    public static function generate(): string
    {
        return bin2hex(random_bytes(32));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Parses "name:hash,name2:hash" into [name => hash]. Blank and malformed
     * entries (missing name, or a hash that isn't 64 hex chars) are ignored.
     *
     * @return array<string, string>
     */
    public static function parse(string $env): array
    {
        $tokens = [];

        foreach (explode(',', $env) as $entry) {
            $entry = trim($entry);

            if ($entry === '' || ! str_contains($entry, ':')) {
                continue;
            }

            [$name, $hash] = array_map('trim', explode(':', $entry, 2));
            $hash          = strtolower($hash);

            if ($name === '' || ! preg_match('/^[a-f0-9]{64}$/', $hash)) {
                continue;
            }

            $tokens[$name] = $hash;
        }

        return $tokens;
    }

    /**
     * Returns the name of the token matching $bearer, or null. Compares against
     * every entry with hash_equals() (no early exit) so timing doesn't reveal
     * which entry matched.
     *
     * @param array<string, string> $tokens [name => hash], as returned by parse()
     */
    public static function verify(string $bearer, array $tokens): ?string
    {
        if ($bearer === '') {
            return null;
        }

        $hash  = self::hash($bearer);
        $match = null;

        foreach ($tokens as $name => $expected) {
            if (hash_equals($expected, $hash) && $match === null) {
                $match = (string) $name;
            }
        }

        return $match;
    }
}
