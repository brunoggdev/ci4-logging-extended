<?php

declare(strict_types=1);

namespace Brunoggdev\LoggingExtended\Tests;

use Brunoggdev\LoggingExtended\Auth\ApiTokens;
use Brunoggdev\LoggingExtended\Commands\LogViewerToken;
use CodeIgniter\Test\CIUnitTestCase;
use CodeIgniter\Test\StreamFilterTrait;

/**
 * @internal
 */
final class ApiTokensTest extends CIUnitTestCase
{
    use StreamFilterTrait;

    public function testGenerateReturns64HexCharsAndIsRandom(): void
    {
        $a = ApiTokens::generate();

        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $a);
        $this->assertNotSame($a, ApiTokens::generate());
    }

    public function testHashIsSha256(): void
    {
        $this->assertSame(hash('sha256', 'abc'), ApiTokens::hash('abc'));
    }

    public function testParseReadsNamedEntries(): void
    {
        $h1 = ApiTokens::hash('one');
        $h2 = ApiTokens::hash('two');

        $this->assertSame(
            ['alice' => $h1, 'bob' => $h2],
            ApiTokens::parse(" alice:{$h1} , bob:{$h2} "),
        );
    }

    public function testParseIgnoresBlankAndMalformedEntries(): void
    {
        $h = ApiTokens::hash('one');

        $tokens = ApiTokens::parse(",,nocolon,:{$h},short:abc,bad:" . str_repeat('z', 64) . ",ok:{$h},");

        $this->assertSame(['ok' => $h], $tokens);
        $this->assertSame([], ApiTokens::parse(''));
    }

    public function testVerifyReturnsTokenNameOnMatch(): void
    {
        $tokens = ApiTokens::parse('alice:' . ApiTokens::hash('a-token') . ',bob:' . ApiTokens::hash('b-token'));

        $this->assertSame('bob', ApiTokens::verify('b-token', $tokens));
        $this->assertSame('alice', ApiTokens::verify('a-token', $tokens));
    }

    public function testVerifyReturnsNullOnMismatchOrEmpty(): void
    {
        $tokens = ApiTokens::parse('alice:' . ApiTokens::hash('a-token'));

        $this->assertNull(ApiTokens::verify('wrong', $tokens));
        $this->assertNull(ApiTokens::verify('', $tokens));
        $this->assertNull(ApiTokens::verify('a-token', []));
    }

    // -------------------------------------------------------------------------
    // log-viewer:token --write (.env upsert)
    // -------------------------------------------------------------------------

    public function testUpsertEntryCreatesLineWhenAbsent(): void
    {
        $result = LogViewerToken::upsertEntry("APP=1\n", 'alice', 'alice:hash1');

        $this->assertSame("APP=1\nLOG_VIEWER_API_TOKENS=\"alice:hash1\"\n", str_replace(PHP_EOL, "\n", $result));
    }

    public function testUpsertEntryReplacesSameNameAndKeepsOthers(): void
    {
        $env    = "APP=1\nLOG_VIEWER_API_TOKENS=\"alice:old,bob:hb\"\nOTHER=\$x\n";
        $result = LogViewerToken::upsertEntry($env, 'alice', 'alice:new$1');

        $this->assertSame("APP=1\nLOG_VIEWER_API_TOKENS=\"bob:hb,alice:new\$1\"\nOTHER=\$x\n", $result);
    }

    public function testUpsertEntryAppendsNewName(): void
    {
        $result = LogViewerToken::upsertEntry("LOG_VIEWER_API_TOKENS=bob:hb\n", 'carol', 'carol:hc');

        $this->assertSame("LOG_VIEWER_API_TOKENS=\"bob:hb,carol:hc\"\n", $result);
    }

    // -------------------------------------------------------------------------
    // log-viewer:token input validation
    // -------------------------------------------------------------------------

    public function testInputErrorAcceptsNameWithOrWithoutWriteFlag(): void
    {
        $this->assertNull(LogViewerToken::inputError(['alice']));
        $this->assertNull(LogViewerToken::inputError(['alice', 'write' => null]));
    }

    public function testInputErrorDetectsWriteSwallowingTheName(): void
    {
        // `log-viewer:token --write bob` → CI4 parses write=bob, no positional name
        $this->assertStringContainsString('log-viewer:token <name> --write', (string) LogViewerToken::inputError(['write' => 'bob']));
        // `log-viewer:token alice --write yes`
        $this->assertStringContainsString('--write takes no value', (string) LogViewerToken::inputError(['alice', 'write' => 'yes']));
    }

    public function testInputErrorRejectsMissingOrInvalidName(): void
    {
        $this->assertNotNull(LogViewerToken::inputError([]));
        $this->assertNotNull(LogViewerToken::inputError(['Alice Smith']));
    }

    public function testCommandFailsWithUsageWhenWriteSwallowsName(): void
    {
        command('log-viewer:token --write bob');

        $output = $this->getStreamFilterBuffer();

        $this->assertStringContainsString('--write takes no value, but got "bob"', $output);
        $this->assertStringContainsString('log-viewer:token <name> --write', $output);
        $this->assertStringNotContainsString('LOG_VIEWER_API_TOKENS=', $output);
    }
}
