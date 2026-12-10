<?php

declare(strict_types=1);

namespace Pam\WhatsApp\Support;

use IPLib\Address\IPv4;
use IPLib\Factory;
use IPLib\Range\Type;

/**
 * Server-side HTTP(S) download for `MessageMedia::fromUrl()`.
 *
 * Unless private networks are allowed, every hop resolves its host once, refuses it when any
 * address is not public (loopback, private, link-local and cloud metadata, CGNAT, unspecified,
 * multicast or reserved), and connects to the checked addresses, so a second DNS answer cannot
 * redirect the connection. Redirects are followed here, one hop at a time, and only to HTTP(S).
 * The body is counted while it downloads. The address rules are the ones of
 * `nimbus-notifications-webhook` (push-in/pam).
 *
 * `$timeout` bounds the whole download, every hop included: connecting, the TLS handshake,
 * sending the request, the response headers and the body all wait on one monotonic deadline,
 * so a server that sends one byte at a time cannot hold the caller past it. Each hop is an
 * HTTP/1.0 request (as PHP's http wrapper sends) over a socket this class reads itself.
 *
 * A redirect to another origin (scheme, host or port; an https to http downgrade included) drops
 * the `Authorization`, `Proxy-Authorization` and `Cookie` request headers, for that hop and every
 * later one, even back on the first origin, as curl (without `--location-trusted`), Guzzle and
 * node-fetch do.
 *
 * @internal
 */
final readonly class MediaDownloader
{
    public const int DEFAULT_MAXIMUM_BYTES = 16 * 1024 * 1024;
    public const float DEFAULT_TIMEOUT_SECONDS = 30.0;
    public const string NOT_PUBLIC = 'Media URL destination is not a public address.';
    public const string TIMED_OUT = 'Media download timed out.';
    private const string FAILED = 'Unable to download media URL.';
    private const int MAXIMUM_HEADER_BYTES = 65536;
    private const int MAXIMUM_REDIRECTS = 10;
    private const array REDIRECT_STATUSES = [301, 302, 303, 307, 308];
    /** Request headers that carry credentials: never sent past the first URL's origin. */
    private const array CREDENTIAL_HEADERS = ['authorization', 'proxy-authorization', 'cookie'];

    /** @var \Closure(string): list<string> */
    private \Closure $resolver;
    /** @var \Closure(string): bool */
    private \Closure $isPublic;

    /**
     * @param (\Closure(string): list<string>)|null $resolver The IP addresses of a host name;
     *     defaults to its DNS A and AAAA records plus the system resolver (`/etc/hosts`).
     * @param (\Closure(string): bool)|null $isPublic Whether an IP address may be connected to;
     *     defaults to `isPublicAddress()`.
     * @param float $timeout Seconds for the whole download, redirects included.
     */
    public function __construct(
        private bool $allowPrivateNetwork = false,
        ?\Closure $resolver = null,
        ?\Closure $isPublic = null,
        private float $timeout = self::DEFAULT_TIMEOUT_SECONDS,
    ) {
        if (!is_finite($timeout) || $timeout <= 0) {
            throw new \InvalidArgumentException('Media download timeout must be a positive number of seconds.');
        }
        $this->resolver = $resolver ?? self::lookup(...);
        $this->isPublic = $isPublic ?? self::isPublicAddress(...);
    }

    /**
     * @param list<string> $headerLines Request header lines (`Name: value`), already validated.
     * @param int $maximumBytes 0 for no limit.
     * @return array{body: string, headers: list<string>}
     */
    public function download(string $url, array $headerLines, int $maximumBytes): array
    {
        $deadline = hrtime(true) + (int) ceil($this->timeout * 1e9);
        $origin = $url;
        for ($redirects = 0; ; $redirects++) {
            $response = $this->open($url, $headerLines, $deadline);
            $stream = $response['stream'];
            try {
                $headers = $response['headers'];
                $status = preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0] ?? '', $match) === 1 ? (int) $match[1] : 0;
                if (in_array($status, self::REDIRECT_STATUSES, true)) {
                    $location = self::header($headers, 'Location');
                    if ($location === null || $redirects >= self::MAXIMUM_REDIRECTS) {
                        throw new \RuntimeException(self::FAILED);
                    }
                    $url = self::resolveLocation($url, $location);
                    if (!self::sameOrigin($origin, $url)) {
                        $headerLines = self::withoutCredentials($headerLines);
                    }
                    continue;
                }
                if ($status < 200 || $status > 299) {
                    throw new \RuntimeException(self::FAILED);
                }
                $length = self::header($headers, 'Content-Length');
                if ($maximumBytes > 0 && $length !== null && ctype_digit($length) && (int) $length > $maximumBytes) {
                    throw new \RuntimeException('Media response exceeds the configured size limit.');
                }
                $body = self::receive($stream, $response['rest'], $maximumBytes, $deadline);
                if (strtolower((string) self::header($headers, 'Transfer-Encoding')) === 'chunked') {
                    $body = self::dechunk($body);
                }

                return ['body' => $body, 'headers' => $headers];
            } finally {
                fclose($stream);
            }
        }
    }

    /** @param resource $stream */
    public static function read($stream, int $maximumBytes): string
    {
        $data = '';
        while (!feof($stream)) {
            $chunk = fread($stream, 65536);
            if (!is_string($chunk)) {
                throw new \RuntimeException('Unable to read media response.');
            }
            $data .= $chunk;
            if ($maximumBytes > 0 && strlen($data) > $maximumBytes) {
                throw new \RuntimeException('Media response exceeds the configured size limit.');
            }
        }

        return $data;
    }

    /**
     * Whether two http(s) URLs have the same origin (RFC 6454): scheme, host and port, compared
     * case-insensitively, a trailing dot of the host ignored and the default port filled in. A URL
     * that does not parse has no origin.
     */
    public static function sameOrigin(string $first, string $second): bool
    {
        $origin = self::origin($first);

        return $origin !== null && $origin === self::origin($second);
    }

    public static function isPublicAddress(string $address): bool
    {
        $parsed = filter_var($address, FILTER_VALIDATE_IP) === false ? null : Factory::parseAddressString($address);
        if ($parsed === null) {
            return false;
        }
        // NAT64 (RFC 6052): a DNS64 resolver synthesises 64:ff9b::/96 for IPv4-only hosts, and
        // the gateway connects to the embedded IPv4 address, so that address is the destination.
        if (Factory::parseRangeString('64:ff9b::/96')?->contains($parsed) === true) {
            $parsed = IPv4::fromBytes(array_slice($parsed->getBytes(), 12));
        }

        return $parsed?->getRangeType() === Type::T_PUBLIC;
    }

    /**
     * Sends one hop's request, without following redirects, and reads its response headers.
     *
     * @param list<string> $headerLines
     * @return array{stream: resource, headers: list<string>, rest: string} `headers` starts with
     *     the status line; `rest` is the part of the body read with them.
     */
    private function open(string $url, array $headerLines, int $deadline): array
    {
        $parts = parse_url($url);
        // fromUrl() checks the first URL's scheme, so another one here came from a redirect.
        if (!is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)) {
            throw new \RuntimeException(self::FAILED);
        }
        if (!is_string($parts['host'] ?? null) || preg_match('/[\x00-\x20\x7f\\\\]/', $url) === 1) {
            throw new \InvalidArgumentException('Media URL is invalid.');
        }
        $scheme = strtolower($parts['scheme']);
        $host = $parts['host'];
        $name = rtrim($host, '.');
        $literal = str_starts_with($name, '[') && str_ends_with($name, ']') ? substr($name, 1, -1) : $name;
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $target = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        $target .= isset($parts['query']) ? '?'.$parts['query'] : '';
        $request = self::request($host, $parts, $target, $headerLines);
        if ($this->allowPrivateNetwork) {
            // The system resolver picks the address, as PHP's http wrapper did.
            return self::exchange($scheme, $literal, $port, $literal, $request, $deadline);
        }

        if (filter_var($literal, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$literal];
        } elseif (strlen($name) > 253 || preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?\.)*[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?$/iD', $name) !== 1) {
            throw new \InvalidArgumentException('Media URL host is invalid.');
        } elseif (preg_match('/(?:^|\.)(?:\d+|0x[0-9a-f]*)$/iD', $name) === 1) {
            // Ends in a number: URL parsers read it as an IPv4 address (127.1, 0177.0.0.1, 0x7f.1).
            throw new \RuntimeException(self::NOT_PUBLIC);
        } else {
            $addresses = ($this->resolver)($name);
            if ($addresses === []) {
                throw new \RuntimeException(self::FAILED);
            }
        }
        foreach ($addresses as $address) {
            if (!($this->isPublic)($address)) {
                throw new \RuntimeException(self::NOT_PUBLIC);
            }
        }

        // The socket goes to a checked address; the Host header, the certificate check and SNI
        // carry the host name.
        foreach ($addresses as $address) {
            try {
                return self::exchange($scheme, $address, $port, $literal, $request, $deadline);
            } catch (\RuntimeException $failure) {
                if ($failure->getMessage() === self::TIMED_OUT) {
                    throw $failure;
                }
            }
        }

        throw new \RuntimeException(self::FAILED);
    }

    /**
     * The HTTP/1.0 request of one hop: `Host` (unless given), `Connection: close`, the URL's
     * user info as Basic authorization (unless given), and the request's header lines.
     *
     * @param array<string, int|string> $parts parse_url() of the hop's URL
     * @param list<string> $headerLines
     */
    private static function request(string $host, array $parts, string $target, array $headerLines): string
    {
        $lines = ['GET '.$target.' HTTP/1.0'];
        if (self::header($headerLines, 'Host') === null) {
            $lines[] = 'Host: '.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
        }
        if (isset($parts['user']) && self::header($headerLines, 'Authorization') === null) {
            $credentials = rawurldecode((string) $parts['user']).(isset($parts['pass']) ? ':'.rawurldecode((string) $parts['pass']) : '');
            $lines[] = 'Authorization: Basic '.base64_encode($credentials);
        }
        $lines[] = 'Connection: close';

        return implode("\r\n", [...$lines, ...$headerLines])."\r\n\r\n";
    }

    /**
     * Connects to `$address`, runs the TLS handshake for https (certificate checked against
     * `$peerName`), sends `$request` and reads the response headers, all before `$deadline`.
     *
     * @return array{stream: resource, headers: list<string>, rest: string}
     */
    private static function exchange(string $scheme, string $address, int $port, string $peerName, string $request, int $deadline): array
    {
        $context = stream_context_create(['ssl' => [
            'peer_name' => $peerName,
            'verify_peer' => true,
            'verify_peer_name' => true,
            'SNI_enabled' => true,
        ]]);
        $endpoint = 'tcp://'.(str_contains($address, ':') ? "[{$address}]" : $address).':'.$port;
        $stream = @stream_socket_client($endpoint, $code, $message, self::secondsLeft($deadline), STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($stream)) {
            self::secondsLeft($deadline);
            throw new \RuntimeException(self::FAILED);
        }
        try {
            stream_set_blocking($stream, false);
            if ($scheme === 'https') {
                while (($secured = @stream_socket_enable_crypto($stream, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT)) === 0) {
                    self::wait($stream, $deadline, true);
                }
                if ($secured !== true) {
                    throw new \RuntimeException(self::FAILED);
                }
            }
            for ($sent = 0; $sent < strlen($request);) {
                $written = @fwrite($stream, substr($request, $sent));
                if ($written === false) {
                    throw new \RuntimeException(self::FAILED);
                }
                $sent += $written;
                if ($written === 0) {
                    self::wait($stream, $deadline, false);
                }
            }
            $head = '';
            while (true) {
                $end = strpos($head, "\r\n\r\n");
                if ($end !== false) {
                    break;
                }
                if (strlen($head) > self::MAXIMUM_HEADER_BYTES) {
                    throw new \RuntimeException(self::FAILED);
                }
                $chunk = fread($stream, 8192);
                if ($chunk === false) {
                    throw new \RuntimeException(self::FAILED);
                }
                if ($chunk !== '') {
                    $head .= $chunk;
                    continue;
                }
                if (feof($stream)) {
                    throw new \RuntimeException(self::FAILED);
                }
                self::wait($stream, $deadline, true);
            }
            $headers = array_values(array_filter(
                explode("\r\n", substr($head, 0, $end)),
                static fn (string $line): bool => $line !== '',
            ));

            return ['stream' => $stream, 'headers' => $headers, 'rest' => substr($head, $end + 4)];
        } catch (\Throwable $error) {
            fclose($stream);
            throw $error;
        }
    }

    /**
     * The body after the headers, until the server closes the connection.
     *
     * @param resource $stream A non-blocking stream.
     */
    private static function receive($stream, string $body, int $maximumBytes, int $deadline): string
    {
        while (true) {
            if ($maximumBytes > 0 && strlen($body) > $maximumBytes) {
                throw new \RuntimeException('Media response exceeds the configured size limit.');
            }
            $chunk = fread($stream, 65536);
            if ($chunk === false) {
                throw new \RuntimeException('Unable to read media response.');
            }
            if ($chunk !== '') {
                $body .= $chunk;
                continue;
            }
            if (feof($stream)) {
                return $body;
            }
            self::wait($stream, $deadline, true);
        }
    }

    /** A `Transfer-Encoding: chunked` body, decoded (RFC 9112 7.1; extensions and trailers ignored). */
    private static function dechunk(string $body): string
    {
        $decoded = '';
        $offset = 0;
        while (true) {
            $end = strpos($body, "\r\n", $offset);
            $size = $end === false ? '' : trim(explode(';', substr($body, $offset, $end - $offset), 2)[0]);
            if ($end === false || $size === '' || !ctype_xdigit($size) || strlen($size) > 8) {
                throw new \RuntimeException('Unable to read media response.');
            }
            $length = (int) hexdec($size);
            if ($length === 0) {
                return $decoded;
            }
            if (strlen($body) < $end + 2 + $length + 2) {
                throw new \RuntimeException('Unable to read media response.');
            }
            $decoded .= substr($body, $end + 2, $length);
            $offset = $end + 2 + $length + 2;
        }
    }

    /**
     * Waits until the stream can be read (or written) before the deadline.
     *
     * @param resource $stream
     */
    private static function wait($stream, int $deadline, bool $read): void
    {
        $left = self::secondsLeft($deadline);
        $readable = $read ? [$stream] : null;
        $writable = $read ? null : [$stream];
        $except = null;
        $ready = @stream_select($readable, $writable, $except, (int) $left, (int) (($left - floor($left)) * 1e6));
        if ($ready === false) {
            throw new \RuntimeException(self::FAILED);
        }
        if ($ready === 0) {
            self::secondsLeft($deadline);
        }
    }

    /** Seconds before the deadline; throws once it has passed. */
    private static function secondsLeft(int $deadline): float
    {
        $left = ($deadline - hrtime(true)) / 1e9;
        if ($left <= 0) {
            throw new \RuntimeException(self::TIMED_OUT);
        }

        return $left;
    }

    /** RFC 3986 reference resolution, without dot-segment removal (the server gets the path as sent). */
    private static function resolveLocation(string $base, string $location): string
    {
        $location = explode('#', trim($location), 2)[0];
        if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $location) === 1) {
            return $location;
        }
        $parts = parse_url($base);
        if (!is_array($parts) || !isset($parts['scheme'], $parts['host'])) {
            throw new \RuntimeException(self::FAILED);
        }
        if (str_starts_with($location, '//')) {
            return $parts['scheme'].':'.$location;
        }
        $authority = $parts['scheme'].'://'
            .(isset($parts['user']) ? $parts['user'].(isset($parts['pass']) ? ':'.$parts['pass'] : '').'@' : '')
            .$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        if ($location === '') {
            return $authority.$path.(isset($parts['query']) ? '?'.$parts['query'] : '');
        }
        if (str_starts_with($location, '/')) {
            return $authority.$location;
        }
        if (str_starts_with($location, '?')) {
            return $authority.$path.$location;
        }

        return $authority.substr($path, 0, (int) strrpos($path, '/') + 1).$location;
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        $scheme = strtolower(is_array($parts) ? (string) ($parts['scheme'] ?? '') : '');
        if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true) || !is_string($parts['host'] ?? null)) {
            return null;
        }

        return $scheme.'://'.strtolower(rtrim($parts['host'], '.')).':'.($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
    }

    /**
     * @param list<string> $headerLines
     * @return list<string>
     */
    private static function withoutCredentials(array $headerLines): array
    {
        return array_values(array_filter(
            $headerLines,
            static fn (string $line): bool => !in_array(strtolower(trim(explode(':', $line, 2)[0])), self::CREDENTIAL_HEADERS, true),
        ));
    }

    /** @param list<string> $headers */
    private static function header(array $headers, string $name): ?string
    {
        foreach (array_reverse($headers) as $header) {
            if (str_starts_with(strtolower($header), strtolower($name).':')) {
                return trim(substr($header, strlen($name) + 1));
            }
        }

        return null;
    }

    /**
     * The system resolver's IPv4 addresses (`/etc/hosts`, then DNS), which connections try first,
     * plus the A and AAAA records of the exact name: the trailing dot keeps the resolver's search
     * domains out, so `media` is not answered with the records of `media.lan`.
     *
     * @return list<string>
     */
    private static function lookup(string $host): array
    {
        $addresses = @gethostbynamel($host) ?: [];
        $records = function_exists('dns_get_record') ? @dns_get_record($host.'.', DNS_A | DNS_AAAA) : false;
        foreach (is_array($records) ? $records : [] as $record) {
            $address = $record['ip'] ?? $record['ipv6'] ?? null;
            if (is_string($address)) {
                $addresses[] = $address;
            }
        }

        return array_values(array_unique($addresses));
    }
}
