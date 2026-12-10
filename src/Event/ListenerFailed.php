<?php

declare(strict_types=1);

namespace Pam\WhatsApp\Event;

use Pam\WhatsApp\EventType;

/**
 * An application listener threw while handling an event. The client logged it and kept
 * delivering events: one failing listener, or one message that makes it fail, does not stop
 * `Client::run()`.
 */
final readonly class ListenerFailed
{
    public function __construct(
        public EventType $eventType,
        public \Throwable $exception,
    ) {
    }
}
