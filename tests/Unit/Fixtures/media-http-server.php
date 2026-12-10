<?php

declare(strict_types=1);

// HTTP test server for MediaHttpServer. Listens on every `tcp://host:port` argument after the log
// file, writes "ready" to stdout, answers one request per connection, and logs
// "<local address> <target> <Host header>" per request, and the request's headers as one JSON
// object per line (lowercased names) to "<log>.headers". Routes:
// - `/redirect?to=<url>`: 302 to that URL, `/loop` a 302 to itself;
// - `/bytes/<n>`: n bytes of `a` with Content-Length, `/stream/<n>` the same without it;
// - `/status/<code>`: that status;
// - `/drip/<n>`: the headers at once, then the body one byte (`x`) every 0.5 s, n times;
// - `/drip-headers/<n>`: the status line, then the headers one byte every 0.5 s, n bytes;
// - anything else: 200 `{"secret":"internal"}` as application/json.

/** @var list<string> $argv */
$log = $argv[1];
$listeners = [];
foreach (array_slice($argv, 2) as $address) {
    $listener = stream_socket_server($address, $code, $message);
    if ($listener === false) {
        fwrite(STDERR, "{$address}: {$message}\n");
        exit(1);
    }
    $listeners[] = $listener;
}
echo "ready\n";
while (true) {
    $read = $listeners;
    $write = $except = null;
    if (stream_select($read, $write, $except, null) === false) {
        exit(1);
    }
    foreach ($read as $listener) {
        $client = @stream_socket_accept($listener, 5);
        if ($client === false) {
            continue;
        }
        $head = '';
        while (!str_contains($head, "\r\n\r\n") && !feof($client) && strlen($head) < 65536) {
            $head .= (string) fread($client, 8192);
        }
        $target = explode(' ', (string) strtok($head, "\r\n"))[1] ?? '-';
        $host = preg_match('/^host:\s*(\S+)/mi', $head, $match) === 1 ? $match[1] : '-';
        $local = (string) stream_socket_get_name($client, false);
        file_put_contents($log, substr($local, 0, (int) strrpos($local, ':'))." {$target} {$host}\n", FILE_APPEND);
        $received = [];
        foreach (array_slice(explode("\r\n", substr($head, 0, (int) strpos($head, "\r\n\r\n"))), 1) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $received[strtolower(trim($name))] = trim($value);
        }
        file_put_contents($log.'.headers', json_encode($received, JSON_THROW_ON_ERROR)."\n", FILE_APPEND);
        $path = (string) parse_url($target, PHP_URL_PATH);
        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);
        $location = $path === '/loop' ? '/loop' : ($path === '/redirect' && is_string($query['to'] ?? null) ? $query['to'] : null);
        if ($location !== null) {
            @fwrite($client, "HTTP/1.1 302 Found\r\nLocation: {$location}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
        } elseif (preg_match('#^/(bytes|stream)/(\d+)$#', $path, $match) === 1) {
            $length = (int) $match[2];
            @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/octet-stream\r\n"
                .($match[1] === 'bytes' ? "Content-Length: {$length}\r\n" : '')."Connection: close\r\n\r\n");
            $chunk = str_repeat('a', 65536);
            for ($sent = 0; $sent < $length; $sent += strlen($chunk)) {
                if (@fwrite($client, substr($chunk, 0, min(65536, $length - $sent))) === false) {
                    break;
                }
            }
        } elseif (preg_match('#^/drip/(\d+)$#', $path, $match) === 1) {
            @fwrite($client, "HTTP/1.0 200 OK\r\nContent-Type: application/octet-stream\r\n\r\n");
            for ($sent = 0; $sent < (int) $match[1]; $sent++) {
                usleep(500000);
                if (@fwrite($client, 'x') === false) {
                    break;
                }
            }
        } elseif (preg_match('#^/drip-headers/(\d+)$#', $path, $match) === 1) {
            @fwrite($client, "HTTP/1.0 200 OK\r\n");
            for ($sent = 0; $sent < (int) $match[1]; $sent++) {
                usleep(500000);
                if (@fwrite($client, 'X') === false) {
                    break;
                }
            }
        } elseif (preg_match('#^/status/(\d{3})$#', $path, $match) === 1) {
            @fwrite($client, "HTTP/1.1 {$match[1]} Test\r\nContent-Length: 2\r\nConnection: close\r\n\r\nno");
        } else {
            $body = '{"secret":"internal"}';
            @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n{$body}");
        }
        fclose($client);
    }
}
