<?php

declare(strict_types=1);

namespace Brunoggdev\LoggingExtended\Commands;

use Brunoggdev\LoggingExtended\Auth\ApiTokens;
use CodeIgniter\CLI\BaseCommand;
use CodeIgniter\CLI\CLI;

class LogViewerToken extends BaseCommand
{
    protected $group       = 'LoggingExtended';
    protected $name        = 'log-viewer:token';
    protected $description = 'Generate a named Bearer token for the Log Viewer JSON API (prints it once with its env entry).';
    protected $usage       = 'log-viewer:token <name> [--write]';
    protected $arguments   = [
        'name' => 'Token name, e.g. the developer or agent using it (a-z, 0-9, _ and -).',
    ];
    protected $options = [
        '--write' => 'Add or replace this name\'s entry in LOG_VIEWER_API_TOKENS in .env (other entries are kept).',
    ];

    public function run(array $params): void
    {
        $error = self::inputError($params);

        if ($error !== null) {
            CLI::error($error);
            CLI::error('Usage: php spark log-viewer:token <name> [--write]');

            return;
        }

        $name  = (string) $params[0];
        $write = array_key_exists('write', $params) || CLI::getOption('write') !== null;

        $token = ApiTokens::generate();
        $entry = $name . ':' . ApiTokens::hash($token);

        CLI::write('Token for "' . $name . '" (store it now, it won\'t be shown again):', 'yellow');
        CLI::write($token, 'green');
        CLI::newLine();
        CLI::write('Entry for LOG_VIEWER_API_TOKENS:');
        CLI::write($entry);
        CLI::newLine();
        CLI::write('Example env line (join multiple entries with commas):');
        CLI::write('LOG_VIEWER_API_TOKENS="' . $entry . '"');

        if (! $write) {
            return;
        }

        $envPath = ROOTPATH . '.env';

        if (! file_exists($envPath)) {
            CLI::error('.env file not found at: ' . $envPath);

            return;
        }

        file_put_contents($envPath, self::upsertEntry((string) file_get_contents($envPath), $name, $entry));

        CLI::newLine();
        CLI::write('LOG_VIEWER_API_TOKENS updated in ' . $envPath, 'green');
    }

    /**
     * Returns an error message for invalid input, or null. Catches `--write`
     * swallowing the name (CI4 parses `--write bob` as write=bob), e.g.
     * `log-viewer:token --write bob` or `log-viewer:token alice --write bob`.
     *
     * @param array<int|string, string|null> $params Segments and options, as passed to run()
     */
    public static function inputError(array $params): ?string
    {
        $writeValue = $params['write'] ?? null;

        if (is_string($writeValue) && $writeValue !== '') {
            return sprintf(
                '--write takes no value, but got "%s". Put the name first: php spark log-viewer:token <name> --write',
                $writeValue,
            );
        }

        $name = $params[0] ?? null;

        if (! is_string($name) || ! preg_match('/^[a-z0-9_-]+$/', $name)) {
            return 'The name is required and may only contain a-z, 0-9, _ and -.';
        }

        return null;
    }

    /**
     * Adds or replaces $name's entry inside the LOG_VIEWER_API_TOKENS line of
     * an .env file's contents, keeping other entries. Creates the line if absent.
     */
    public static function upsertEntry(string $contents, string $name, string $entry): string
    {
        $pattern = '/^LOG_VIEWER_API_TOKENS\s*=\s*(.*)$/m';

        if (! preg_match($pattern, $contents)) {
            return rtrim($contents) . PHP_EOL . 'LOG_VIEWER_API_TOKENS="' . $entry . '"' . PHP_EOL;
        }

        // Callback so the replacement is never interpreted as a preg replacement string.
        return preg_replace_callback($pattern, static function (array $m) use ($name, $entry): string {
            $value   = trim(trim($m[1]), '"\'');
            $entries = [];

            foreach (explode(',', $value) as $existing) {
                $existing = trim($existing);

                if ($existing === '' || strstr($existing, ':', true) === $name) {
                    continue;
                }

                $entries[] = $existing;
            }

            $entries[] = $entry;

            return 'LOG_VIEWER_API_TOKENS="' . implode(',', $entries) . '"';
        }, $contents, 1);
    }
}
