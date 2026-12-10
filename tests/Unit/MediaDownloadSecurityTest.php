<?php

declare(strict_types=1);

namespace Pam\WhatsApp\Tests\Unit;

use Pam\WhatsApp\MediaFromURLOptions;
use Pam\WhatsApp\MessageMedia;
use Pam\WhatsApp\Support\MediaDownloader;
use Pam\WhatsApp\Tests\Fixtures\MediaHttpServer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `MessageMedia::fromUrl()` downloads only from public addresses (SSRF), with a default size limit,
 * and `StickerFormatter` keeps its FFmpeg files out of the shared temp directory.
 *
 * The tests that go through `MediaDownloader` directly mark 127.0.0.2 as public, to stand for a
 * public server the test controls; every other address goes through the real classification.
 */
final class MediaDownloadSecurityTest extends TestCase
{
    private const string PUBLIC_STAND_IN = '127.0.0.2';
    /** Credential headers in the case an application may write them, and two that are not. */
    private const array REQUEST_HEADERS = [
        'authorization: Bearer SECRET-556',
        'COOKIE: sid=COOKIE-556',
        'Proxy-Authorization: Basic cHJveHk6c2VjcmV0',
        'Accept: image/*',
        'X-Trace: 556',
    ];
    private const array SENT_CREDENTIALS = [
        'authorization' => 'Bearer SECRET-556',
        'cookie' => 'sid=COOKIE-556',
        'proxy-authorization' => 'Basic cHJveHk6c2VjcmV0',
    ];

    private MediaHttpServer $server;

    protected function setUp(): void
    {
        $this->server = new MediaHttpServer('127.0.0.1', '::1', self::PUBLIC_STAND_IN);
    }

    protected function tearDown(): void
    {
        $this->server->stop();
    }

    /** @return iterable<string, array{string}> */
    public static function nonPublicUrls(): iterable
    {
        yield 'IPv4 loopback' => ['http://127.0.0.1:{port}/latest/meta-data/creds.json'];
        yield 'IPv6 loopback' => ['http://[::1]:{port}/creds.json'];
        yield 'name resolving to loopback' => ['http://localhost:{port}/creds.json'];
        yield 'unspecified address' => ['http://0.0.0.0:{port}/creds.json'];
        yield 'IPv4-mapped loopback' => ['http://[::ffff:127.0.0.1]:{port}/creds.json'];
        yield 'short IPv4 form' => ['http://127.1:{port}/creds.json'];
        yield 'octal IPv4 form' => ['http://0177.0.0.1:{port}/creds.json'];
        yield 'RFC 1918' => ['http://10.0.0.1:{port}/creds.json'];
        yield 'cloud metadata' => ['http://169.254.169.254/latest/meta-data/creds.json'];
        yield 'CGNAT' => ['http://100.64.0.1:{port}/creds.json'];
        yield 'IPv6 ULA' => ['https://[fd00::1]/creds.json'];
        yield 'NAT64 of loopback' => ['http://[64:ff9b::7f00:1]/creds.json'];
    }

    #[DataProvider('nonPublicUrls')]
    public function testFromUrlRefusesNonPublicDestinationsWithoutConnecting(string $url): void
    {
        self::assertSame(
            MediaDownloader::NOT_PUBLIC,
            self::failureOf(fn () => MessageMedia::fromUrl(str_replace('{port}', (string) $this->server->port, $url))),
        );
        self::assertSame([], $this->server->requests());
    }

    /** Red on 1.2.2 through the public API; testEachRedirectHopIsChecked shows the hop that is refused. */
    public function testFromUrlRefusesARedirectToAnInternalService(): void
    {
        $this->expectExceptionObject(new \RuntimeException(MediaDownloader::NOT_PUBLIC));
        MessageMedia::fromUrl(
            $this->url('127.0.0.1', '/redirect?to='.rawurlencode($this->url('127.0.0.1', '/creds'))),
            new MediaFromURLOptions(unsafeMime: true),
        );
    }

    public function testAHostWithAnyNonPublicAddressIsRefused(): void
    {
        $downloader = new MediaDownloader(resolver: static fn (string $host): array => ['2606:4700::1111', '127.0.0.1']);

        self::assertSame(
            MediaDownloader::NOT_PUBLIC,
            self::failureOf(fn () => $downloader->download("http://media.test:{$this->server->port}/photo.json", [], 0)),
        );
        self::assertSame([], $this->server->requests());
    }

    public function testTheConnectionGoesToTheCheckedAddressWithTheOriginalHost(): void
    {
        $lookups = 0;
        // A second lookup would answer loopback (DNS rebinding).
        $downloader = $this->downloader(static function (string $host) use (&$lookups): array {
            return ++$lookups === 1 ? [self::PUBLIC_STAND_IN] : ['127.0.0.1'];
        });

        $response = $downloader->download("http://media.test:{$this->server->port}/photo.json", ['Accept: image/*'], 0);

        self::assertSame('{"secret":"internal"}', $response['body']);
        self::assertSame(1, $lookups, 'One lookup per hop: a second answer (DNS rebinding) is never used.');
        self::assertSame(
            [self::PUBLIC_STAND_IN." /photo.json media.test:{$this->server->port}"],
            $this->server->requests(),
        );
    }

    public function testEachRedirectHopIsChecked(): void
    {
        $downloader = $this->downloader();
        $internal = $this->url('127.0.0.1', '/creds');

        self::assertSame(
            MediaDownloader::NOT_PUBLIC,
            self::failureOf(fn () => $downloader->download($this->url(self::PUBLIC_STAND_IN, '/redirect?to='.rawurlencode($internal)), [], 0)),
        );
        self::assertSame(
            [self::PUBLIC_STAND_IN.' /redirect?to='.rawurlencode($internal).' '.self::PUBLIC_STAND_IN.":{$this->server->port}"],
            $this->server->requests(),
            'The public hop is served and the internal one is never contacted.',
        );
    }

    public function testARedirectToCloudMetadataIsRefused(): void
    {
        $this->expectExceptionObject(new \RuntimeException(MediaDownloader::NOT_PUBLIC));
        $this->downloader()->download($this->url(
            self::PUBLIC_STAND_IN,
            '/redirect?to='.rawurlencode('http://169.254.169.254/latest/meta-data/iam/security-credentials/'),
        ), [], 0);
    }

    public function testRedirectsBetweenPublicAddressesAreFollowed(): void
    {
        $response = $this->downloader()->download($this->url(self::PUBLIC_STAND_IN, '/redirect?to=%2Ffinal'), [], 0);

        self::assertSame('{"secret":"internal"}', $response['body']);
        self::assertSame(self::PUBLIC_STAND_IN.' /final '.self::PUBLIC_STAND_IN.":{$this->server->port}", $this->server->requests()[1] ?? null);
    }

    /**
     * Credentials stay on the first URL's origin (#556): a redirect to another host or port drops
     * them for that hop and every later one, whatever the case of the header name.
     *
     * @return iterable<string, array{\Closure(int, int): string, int}>
     */
    public static function crossOriginRedirects(): iterable
    {
        yield 'another host' => [static fn (int $port, int $other): string => "http://other.test:{$port}/final", 1];
        yield 'another port of the same host' => [static fn (int $port, int $other): string => "http://media.test:{$other}/final", 1];
        yield 'another host, then back to the first one' => [
            static fn (int $port, int $other): string => "http://other.test:{$port}/redirect?to=".rawurlencode("http://media.test:{$port}/final"),
            2,
        ];
    }

    /** @param \Closure(int, int): string $to */
    #[DataProvider('crossOriginRedirects')]
    public function testCredentialsDoNotFollowARedirectToAnotherOrigin(\Closure $to, int $laterHops): void
    {
        $other = new MediaHttpServer(self::PUBLIC_STAND_IN);
        try {
            $response = $this->downloader(static fn (string $host): array => [self::PUBLIC_STAND_IN])->download(
                "http://media.test:{$this->server->port}/redirect?to=".rawurlencode($to($this->server->port, $other->port)),
                self::REQUEST_HEADERS,
                0,
            );
            self::assertSame('{"secret":"internal"}', $response['body']);
            $hops = [...$this->server->requestHeaders(), ...$other->requestHeaders()];
        } finally {
            $other->stop();
        }
        self::assertCount(1 + $laterHops, $hops);
        self::assertSame(self::SENT_CREDENTIALS, array_intersect_key($hops[0], self::SENT_CREDENTIALS), 'The first origin gets the credentials.');
        foreach (array_slice($hops, 1) as $hop) {
            self::assertSame([], array_intersect_key($hop, self::SENT_CREDENTIALS), 'No credential after the origin changed.');
            self::assertSame(['accept' => 'image/*', 'x-trace' => '556'], array_intersect_key($hop, ['accept' => 0, 'x-trace' => 0]));
        }
    }

    public function testCredentialsFollowARedirectWithinTheOrigin(): void
    {
        $port = $this->server->port;
        $this->downloader(static fn (string $host): array => [self::PUBLIC_STAND_IN])->download(
            "http://media.test:{$port}/redirect?to=".rawurlencode("http://MEDIA.test.:{$port}/redirect?to=%2Ffinal"),
            self::REQUEST_HEADERS,
            0,
        );
        $hops = $this->server->requestHeaders();
        self::assertCount(3, $hops);
        foreach ($hops as $hop) {
            self::assertSame(self::SENT_CREDENTIALS + ['accept' => 'image/*', 'x-trace' => '556'], array_intersect_key($hop, self::SENT_CREDENTIALS + ['accept' => 0, 'x-trace' => 0]));
        }
    }

    public function testOriginsCompareSchemeHostAndPort(): void
    {
        self::assertTrue(MediaDownloader::sameOrigin('https://media.test/a', 'https://Media.Test.:443/b?c'));
        self::assertTrue(MediaDownloader::sameOrigin('http://user:pass@media.test/a', 'HTTP://media.test:80/'));
        self::assertTrue(MediaDownloader::sameOrigin('http://[::1]:8080/', 'http://[::1]:8080/x'));
        self::assertFalse(MediaDownloader::sameOrigin('https://media.test/a', 'http://media.test/a'), 'An https to http downgrade');
        self::assertFalse(MediaDownloader::sameOrigin('https://media.test/a', 'https://media.test:8443/a'));
        self::assertFalse(MediaDownloader::sameOrigin('http://media.test/a', 'http://media.test.evil.test/a'));
        self::assertFalse(MediaDownloader::sameOrigin('http://media.test/a', 'file:///etc/hostname'));
        self::assertFalse(MediaDownloader::sameOrigin('not a url', 'not a url'));
    }

    public function testRedirectsToOtherSchemesAndRedirectLoopsFail(): void
    {
        foreach (['/redirect?to='.rawurlencode('file:///etc/hostname'), '/loop'] as $target) {
            self::assertSame(
                'Unable to download media URL.',
                self::failureOf(fn () => $this->downloader()->download($this->url(self::PUBLIC_STAND_IN, $target), [], 0)),
                $target,
            );
        }
        self::assertCount(1 + 11, $this->server->requests(), 'The loop stops after 10 redirects.');
    }

    public function testHttpErrorsFail(): void
    {
        $this->expectExceptionObject(new \RuntimeException('Unable to download media URL.'));
        MessageMedia::fromUrl($this->url('127.0.0.1', '/status/404'), new MediaFromURLOptions(unsafeMime: true, allowPrivateNetwork: true));
    }

    public function testPrivateNetworksCanBeAllowedExplicitly(): void
    {
        $media = MessageMedia::fromUrl(
            $this->url('127.0.0.1', '/redirect?to=%2Fcreds.json'),
            new MediaFromURLOptions(unsafeMime: true, allowPrivateNetwork: true),
        );

        self::assertSame('{"secret":"internal"}', base64_decode($media->data, true));
        self::assertSame('application/json', $media->mimetype);
    }

    /** @return iterable<string, array{string}> */
    public static function oversizedBodies(): iterable
    {
        yield 'with Content-Length' => ['/bytes/'];
        yield 'without Content-Length' => ['/stream/'];
    }

    #[DataProvider('oversizedBodies')]
    public function testTheDefaultSizeLimitIs16MiB(string $route): void
    {
        $options = new MediaFromURLOptions(unsafeMime: true, allowPrivateNetwork: true);
        $limit = 16 * 1024 * 1024;
        self::assertSame($limit, MessageMedia::fromUrl($this->url('127.0.0.1', $route.$limit), $options)->filesize);

        memory_reset_peak_usage();
        $before = memory_get_usage();
        self::assertSame(
            'Media response exceeds the configured size limit.',
            self::failureOf(fn () => MessageMedia::fromUrl($this->url('127.0.0.1', $route.'300000000'), $options)),
        );
        self::assertLessThan(2 * $limit, memory_get_peak_usage() - $before, 'The download stops at the limit.');
    }

    public function testAnExplicitSizeStillApplies(): void
    {
        $this->expectExceptionObject(new \RuntimeException('Media response exceeds the configured size limit.'));
        MessageMedia::fromUrl(
            $this->url('127.0.0.1', '/stream/2048'),
            new MediaFromURLOptions(unsafeMime: true, reqOptions: ['size' => 1024], allowPrivateNetwork: true),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function slowResponses(): iterable
    {
        yield 'body one byte every 0.5 s' => ['/drip/20'];
        yield 'headers one byte every 0.5 s' => ['/drip-headers/20'];
        yield 'a redirect, then a slow body' => ['/redirect?to=%2Fdrip%2F20'];
    }

    /**
     * The timeout bounds the whole download (#474): a server that sends a byte now and then,
     * which a per-read timeout never ends, is cut at the deadline, redirects included.
     */
    #[DataProvider('slowResponses')]
    public function testTheTimeoutBoundsTheWholeDownload(string $target): void
    {
        $downloader = new MediaDownloader(
            resolver: static fn (string $host): array => [self::PUBLIC_STAND_IN],
            isPublic: static fn (string $address): bool => $address === self::PUBLIC_STAND_IN,
            timeout: 1.0,
        );
        $started = hrtime(true);
        $failure = self::failureOf(fn () => $downloader->download("http://media.test:{$this->server->port}{$target}", [], 0));
        $elapsed = (hrtime(true) - $started) / 1e9;

        self::assertSame(MediaDownloader::TIMED_OUT, $failure);
        self::assertGreaterThanOrEqual(0.9, $elapsed);
        self::assertLessThan(2.0, $elapsed, 'The download stops at the deadline, not at the end of the drip.');
    }

    public function testASlowDownloadWithinTheTimeoutCompletes(): void
    {
        $response = (new MediaDownloader(
            resolver: static fn (string $host): array => [self::PUBLIC_STAND_IN],
            isPublic: static fn (string $address): bool => $address === self::PUBLIC_STAND_IN,
            timeout: 5.0,
        ))->download("http://media.test:{$this->server->port}/drip/3", [], 0);

        self::assertSame('xxx', $response['body']);
        self::assertSame('HTTP/1.0 200 OK', $response['headers'][0] ?? null);
    }

    public function testFromUrlTakesTheTimeoutFromReqOptions(): void
    {
        $options = static fn (mixed $timeout): MediaFromURLOptions => new MediaFromURLOptions(
            unsafeMime: true,
            reqOptions: ['timeout' => $timeout],
            allowPrivateNetwork: true,
        );
        $started = hrtime(true);
        self::assertSame(
            MediaDownloader::TIMED_OUT,
            self::failureOf(fn () => MessageMedia::fromUrl($this->url('127.0.0.1', '/drip/20'), $options(1))),
        );
        self::assertLessThan(2.0, (hrtime(true) - $started) / 1e9);
        foreach ([0, -1, 'soon', NAN, INF] as $invalid) {
            try {
                MessageMedia::fromUrl($this->url('127.0.0.1', '/photo.json'), $options($invalid));
                self::fail('Accepted the timeout '.var_export($invalid, true));
            } catch (\InvalidArgumentException $error) {
                self::assertSame('Media request timeout must be a positive number of seconds.', $error->getMessage());
            }
        }
    }

    public function testStickerConversionCannotBeRedirectedByAPlantedSymlink(): void
    {
        $shared = sys_get_temp_dir().'/pam-wa-shared-'.bin2hex(random_bytes(6));
        mkdir($shared, 0777);
        $victim = $shared.'-victim.txt';
        file_put_contents($victim, 'victim');
        // Stands in for FFmpeg, after another user of the temp directory won the race: every file in
        // the shared directory gets a symlink next to it named like the old output (`<input>.webp`).
        $ffmpeg = $shared.'-ffmpeg';
        file_put_contents($ffmpeg, "#!/bin/sh\n"
            .'for f in '.escapeshellarg($shared)."/*; do [ -f \"\$f\" ] && ln -s ".escapeshellarg($victim)." \"\$f.webp\"; done\n"
            ."for out; do :; done\nprintf 'RIFF\\000\\000\\000\\000WEBPVP8X' > \"\$out\"\n");
        chmod($ffmpeg, 0700);
        $script = sprintf(
            'require %s; $m = (new Pam\WhatsApp\Support\StickerFormatter(%s))->formatVideo(new Pam\WhatsApp\MessageMedia("video/mp4", base64_encode("video"))); echo $m->mimetype;',
            var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true),
            var_export($ffmpeg, true),
        );
        try {
            exec(implode(' ', array_map(escapeshellarg(...), [PHP_BINARY, '-d', 'sys_temp_dir='.$shared, '-r', $script])).' 2>&1', $output, $status);

            self::assertSame([0, ['image/webp']], [$status, $output]);
            self::assertSame('victim', file_get_contents($victim));
            self::assertSame([], array_values(array_diff((array) scandir($shared), ['.', '..'])), 'The private directory is removed.');
        } finally {
            array_map(unlink(...), array_filter((array) glob($shared.'/*'), is_string(...)));
            @rmdir($shared);
            @unlink($victim);
            @unlink($ffmpeg);
        }
    }

    /** The message of the RuntimeException that $call throws, or a note that it threw none. */
    private static function failureOf(\Closure $call): string
    {
        try {
            $call();
        } catch (\RuntimeException $exception) {
            return $exception->getMessage();
        }

        return '(no exception)';
    }

    /** @param (\Closure(string): list<string>)|null $resolver */
    private function downloader(?\Closure $resolver = null): MediaDownloader
    {
        return new MediaDownloader(
            resolver: $resolver,
            isPublic: static fn (string $address): bool => $address === self::PUBLIC_STAND_IN || MediaDownloader::isPublicAddress($address),
        );
    }

    private function url(string $host, string $target): string
    {
        return "http://{$host}:{$this->server->port}{$target}";
    }
}
