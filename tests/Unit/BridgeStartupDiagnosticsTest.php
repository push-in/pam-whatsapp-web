<?php

declare(strict_types=1);

namespace Pam\WhatsApp\Tests\Unit;

use Pam\Browser\Exception\ProtocolException;
use Pam\WhatsApp\Bridge\BridgeStartupDiagnostics;
use Pam\WhatsApp\Exception\BridgeException;
use PHPUnit\Framework\TestCase;

final class BridgeStartupDiagnosticsTest extends TestCase
{
    public function testATimedOutStartupThrowsTheDiagnosticsWithTheOriginalException(): void
    {
        $timeout = new ProtocolException('Timed out waiting for a JavaScript condition.');
        $asked = [];
        $page = static function (string $expression) use (&$asked): mixed {
            $asked[] = $expression;

            return match ($expression) {
                'location.href' => 'https://web.whatsapp.com/',
                'document.readyState' => 'complete',
                'globalThis.__pamWhatsAppBridgeState' => 1,
            };
        };

        $failure = BridgeStartupDiagnostics::failure($timeout, $page);

        self::assertInstanceOf(BridgeException::class, $failure);
        self::assertSame($timeout, $failure->getPrevious());
        self::assertSame(
            'WhatsApp Web bridge did not start: Timed out waiting for a JavaScript condition. '
                .'(url: "https://web.whatsapp.com/", readyState: "complete", bridgeState: 1)',
            $failure->getMessage(),
        );
        self::assertSame(
            ['url' => '"https://web.whatsapp.com/"', 'readyState' => '"complete"', 'bridgeState' => '1'],
            $failure->diagnostics(),
        );
        // Only the URL and the states: no page text (title, body) is read.
        self::assertSame(['location.href', 'document.readyState', 'globalThis.__pamWhatsAppBridgeState'], $asked);
    }

    public function testAPageThatCannotAnswerIsReportedPerDiagnostic(): void
    {
        $page = static function (string $expression): mixed {
            if ($expression === 'location.href') {
                throw new ProtocolException('Target closed.');
            }

            return null;
        };

        $diagnostics = BridgeStartupDiagnostics::collect($page);

        self::assertSame('unavailable ('.ProtocolException::class.': Target closed.)', $diagnostics['url']);
        self::assertSame('null', $diagnostics['readyState']);
        self::assertSame('null', $diagnostics['bridgeState']);
    }

    public function testPageControlledValuesAreBoundedAndValidUtf8(): void
    {
        $page = static fn (string $expression): mixed => match ($expression) {
            'location.href' => 'https://web.whatsapp.com/?'.str_repeat('é', 2_000),
            'document.readyState' => "bad \xC3\x28 utf-8",
            default => ['nested' => true],
        };

        $diagnostics = BridgeStartupDiagnostics::collect($page);

        self::assertLessThanOrEqual(512 + strlen('…'), strlen($diagnostics['url']));
        self::assertStringEndsWith('…', $diagnostics['url']);
        self::assertTrue(mb_check_encoding($diagnostics['url'], 'UTF-8'));
        self::assertTrue(mb_check_encoding($diagnostics['readyState'], 'UTF-8'));
        self::assertSame('{"nested":true}', $diagnostics['bridgeState']);
    }

    public function testOtherBridgeExceptionsHaveNoDiagnostics(): void
    {
        self::assertSame([], (new BridgeException('Bridge payload must be an object.'))->diagnostics());
    }

    public function testTheSessionNoLongerWritesToStandardError(): void
    {
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src')) as $file) {
            if ($file->isFile() && $file->getExtension() === 'php') {
                self::assertStringNotContainsString('STDERR', (string) file_get_contents($file->getPathname()), $file->getPathname());
            }
        }
    }
}
