<?php

declare(strict_types=1);

namespace Pam\WhatsApp\Tests\Fixtures;

/**
 * A real HTTP server in a child process (media-http-server.php), listening on one port of every
 * given address, so tests can see which address a download connected to and with which Host.
 */
final class MediaHttpServer
{
    public readonly int $port;
    /** @var resource */
    private $process;
    private readonly string $log;

    public function __construct(string ...$hosts)
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'pam-wa-http-');
        $this->port = self::freePort($hosts[0] ?? '127.0.0.1');
        $command = [PHP_BINARY, __DIR__.'/media-http-server.php', $this->log];
        foreach ($hosts as $host) {
            $command[] = 'tcp://'.(str_contains($host, ':') ? "[{$host}]" : $host).":{$this->port}";
        }
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new \RuntimeException('Cannot start the test HTTP server.');
        }
        $this->process = $process;
        if (trim((string) fgets($pipes[1])) !== 'ready') {
            $error = stream_get_contents($pipes[2]);
            $this->stop();
            throw new \RuntimeException('Test HTTP server failed: '.$error);
        }
    }

    /** @return list<string> "<local address> <target> <Host header>" per request, in order. */
    public function requests(): array
    {
        $lines = file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return $lines === false ? [] : $lines;
    }

    /** @return list<array<string, string>> The headers of each request (lowercased names), in order. */
    public function requestHeaders(): array
    {
        $lines = @file($this->log.'.headers', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $requests = [];
        foreach ($lines === false ? [] : $lines as $line) {
            $headers = json_decode($line, true, 4, JSON_THROW_ON_ERROR);
            $requests[] = is_array($headers) ? array_map(strval(...), $headers) : [];
        }

        return $requests;
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        @unlink($this->log);
        @unlink($this->log.'.headers');
    }

    private static function freePort(string $host): int
    {
        $probe = stream_socket_server("tcp://{$host}:0");
        if ($probe === false) {
            throw new \RuntimeException("Cannot listen on {$host}.");
        }
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
