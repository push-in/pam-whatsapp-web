<?php

declare(strict_types=1);

namespace Pam\WhatsApp;

final readonly class MediaFromURLOptions
{
    /**
     * @param array<string, mixed>|null $reqOptions `headers` (array of strings), `size` (bytes;
     *     defaults to 16 MiB, 0 for no limit) and `timeout` (seconds for the whole download,
     *     redirects included; defaults to 30) for the server-side download.
     * @param bool $allowPrivateNetwork Also download from loopback, private, link-local (cloud
     *     metadata) and other non-public addresses. Unsafe when the URL comes from a user: they can
     *     make the server fetch internal services and send the answer back to them (SSRF).
     */
    public function __construct(
        public bool $unsafeMime = false,
        public ?string $filename = null,
        public ?Client $client = null,
        public ?array $reqOptions = null,
        public bool $allowPrivateNetwork = false,
    ) {
    }
}
