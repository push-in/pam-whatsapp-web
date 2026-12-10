<?php

declare(strict_types=1);

namespace Pam\WhatsApp;

final class EventDispatcher
{
    /** @var array<int, list<callable>> */
    private array $listeners = [];

    /**
     * @param (\Closure(EventType, \Throwable): void)|null $onFailure Receives what a listener
     *     throws, and the next listeners still run. Without it, the exception propagates.
     */
    public function __construct(private readonly ?\Closure $onFailure = null)
    {
    }

    public function on(EventType $type, callable $listener): void
    {
        $this->listeners[$type->value][] = $listener;
    }

    public function dispatch(EventType $type, object $event): void
    {
        foreach ($this->listeners[$type->value] ?? [] as $listener) {
            $this->call($type, $listener, $event);
        }
    }

    /** Calls one listener under the same failure rule as dispatch(). */
    public function call(EventType $type, callable $listener, object $event): void
    {
        if ($this->onFailure === null) {
            $listener($event);

            return;
        }
        try {
            $listener($event);
        } catch (\Throwable $exception) {
            ($this->onFailure)($type, $exception);
        }
    }
}
