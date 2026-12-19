<?php

declare(strict_types=1);

namespace Pam\WhatsApp\Bridge;

use Pam\WhatsApp\Exception\BridgeException;

/**
 * What the page looked like when the bridge did not come up in time: the
 * page URL, its `document.readyState` and the bridge's install state. No
 * page text is read.
 *
 * @internal
 */
final class BridgeStartupDiagnostics
{
    /** Page expressions read after a startup timeout, by diagnostic name. */
    public const array EXPRESSIONS = [
        'url' => 'location.href',
        'readyState' => 'document.readyState',
        'bridgeState' => 'globalThis.__pamWhatsAppBridgeState',
    ];

    /** Longest value kept per diagnostic, in bytes (the page controls these values). */
    private const int MAX_VALUE_BYTES = 512;

    /**
     * The startup failure to throw: a BridgeException with the original
     * message, the diagnostics and the original exception as `previous`.
     *
     * @param callable(string): mixed $evaluate evaluates a page expression
     */
    public static function failure(\Throwable $timeout, callable $evaluate): BridgeException
    {
        $diagnostics = self::collect($evaluate);
        $details = [];
        foreach ($diagnostics as $name => $value) {
            $details[] = $name.': '.$value;
        }

        return BridgeException::withDiagnostics(
            'WhatsApp Web bridge did not start: '.$timeout->getMessage().' ('.implode(', ', $details).')',
            $diagnostics,
            $timeout,
        );
    }

    /**
     * Each diagnostic as JSON, or `unavailable (<exception class>: <message>)`
     * when the page could not answer (it may be why the bridge did not start).
     *
     * @param callable(string): mixed $evaluate
     * @return array<string, string>
     */
    public static function collect(callable $evaluate): array
    {
        $diagnostics = [];
        foreach (self::EXPRESSIONS as $name => $expression) {
            try {
                $value = json_encode(
                    $evaluate($expression),
                    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
                );
                $diagnostics[$name] = self::bounded($value === false ? 'null' : $value);
            } catch (\Throwable $error) {
                $diagnostics[$name] = self::bounded('unavailable ('.$error::class.': '.$error->getMessage().')');
            }
        }

        return $diagnostics;
    }

    private static function bounded(string $value): string
    {
        if (strlen($value) <= self::MAX_VALUE_BYTES) {
            return $value;
        }

        return mb_strcut($value, 0, self::MAX_VALUE_BYTES, 'UTF-8').'…';
    }
}
