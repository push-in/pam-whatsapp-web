<?php

declare(strict_types=1);

namespace Pam\WhatsApp\Exception;

final class BridgeException extends WhatsAppException
{
    /** @var array<string, string> */
    private array $diagnostics = [];

    /**
     * @param array<string, string> $diagnostics
     */
    public static function withDiagnostics(string $message, array $diagnostics, ?\Throwable $previous = null): self
    {
        $exception = new self($message, 0, $previous);
        $exception->diagnostics = $diagnostics;

        return $exception;
    }

    /**
     * What the client saw when the bridge failed, by name (for a startup
     * timeout: `url`, `readyState` and `bridgeState`, each as JSON). Empty
     * for other bridge failures.
     *
     * @return array<string, string>
     */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }
}
