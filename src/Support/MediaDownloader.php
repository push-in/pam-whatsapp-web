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
 * @internal
 */
final readonly class MediaDownloader
{
    public const int DEFAULT_MAXIMUM_BYTES = 16 * 1024 * 1024;
    public const string NOT_PUBLIC = 'Media URL destination is not a public address.';
    private const string FAILED = 'Unable to download media URL.';
    private const int MAXIMUM_REDIRECTS = 10;
    private const array REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    /** @var \Closure(string): list<string> */
    private \Closure $resolver;
    /** @var \Closure(string): bool */
    private \Closure $isPublic;

    /**
     * @param (\Closure(string): list<string>)|null $resolver The IP addresses of a host name;
     *     defaults to its DNS A and AAAA records plus the system resolver (`/etc/hosts`).
     * @param (\Closure(string): bool)|null $isPublic Whether an IP address may be connected to;
     *     defaults to `isPublicAddress()`.
     */
    public function __construct(
        private bool $allowPrivateNetwork = false,
        ?\Closure $resolver = null,
        ?\Closure $isPublic = null,
        private float $timeout = 30.0,
    ) {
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
        for ($redirects = 0; ; $redirects++) {
            $stream = $this->open($url, $headerLines);
            try {
                $metadata = stream_get_meta_data($stream);
                $headers = array_values(array_filter(
                    is_array($metadata['wrapper_data'] ?? null) ? $metadata['wrapper_data'] : [],
                    is_string(...),
                ));
                $status = preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0] ?? '', $match) === 1 ? (int) $match[1] : 0;
                if (in_array($status, self::REDIRECT_STATUSES, true)) {
                    $location = self::header($headers, 'Location');
                    if ($location === null || $redirects >= self::MAXIMUM_REDIRECTS) {
                        throw new \RuntimeException(self::FAILED);
                    }
                    $url = self::resolveLocation($url, $location);
                    continue;
                }
                if ($status < 200 || $status > 299) {
                    throw new \RuntimeException(self::FAILED);
                }
                $length = self::header($headers, 'Content-Length');
                if ($maximumBytes > 0 && $length !== null && ctype_digit($length) && (int) $length > $maximumBytes) {
                    throw new \RuntimeException('Media response exceeds the configured size limit.');
                }

                return ['body' => self::read($stream, $maximumBytes), 'headers' => $headers];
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
     * Opens one hop without following redirects. The stream reports every HTTP status.
     *
     * @param list<string> $headerLines
     * @return resource
     */
    private function open(string $url, array $headerLines)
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
        $http = [
            'method' => 'GET',
            'header' => implode("\r\n", $headerLines),
            'timeout' => $this->timeout,
            'follow_location' => 0,
            'ignore_errors' => true,
        ];
        if ($this->allowPrivateNetwork) {
            $stream = @fopen($url, 'rb', false, stream_context_create(['http' => $http]));
            if (!is_resource($stream)) {
                throw new \RuntimeException(self::FAILED);
            }

            return $stream;
        }

        $name = rtrim($host, '.');
        $literal = str_starts_with($name, '[') && str_ends_with($name, ']') ? substr($name, 1, -1) : $name;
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

        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $hostHeader = self::header($headerLines, 'Host') === null ? ['Host: '.$host.$port] : [];
        $http['header'] = implode("\r\n", [...$hostHeader, ...$headerLines]);
        $context = ['http' => $http];
        if ($scheme === 'https') {
            // The certificate is checked against the host name, and SNI carries it, while the
            // socket goes to the checked address.
            $context['ssl'] = ['peer_name' => $literal, 'verify_peer' => true, 'verify_peer_name' => true];
        }
        $userInfo = isset($parts['user']) ? $parts['user'].(isset($parts['pass']) ? ':'.$parts['pass'] : '').'@' : '';
        $target = ($parts['path'] ?? '') === '' ? '/' : $parts['path'];
        $target .= isset($parts['query']) ? '?'.$parts['query'] : '';
        foreach ($addresses as $address) {
            $pinned = $scheme.'://'.$userInfo.(str_contains($address, ':') ? "[{$address}]" : $address).$port.$target;
            $stream = @fopen($pinned, 'rb', false, stream_context_create($context));
            if (is_resource($stream)) {
                return $stream;
            }
        }

        throw new \RuntimeException(self::FAILED);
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
