<?php

declare(strict_types=1);

// Saves the media of every message received, chunk by chunk, to
// examples/downloads, and stops a file at 100 MiB: whoever sends the message
// decides its size, so the whole file is never held in memory.
//
//   pam examples/download-media.php
//
// It uses the session that examples/listen.php links (examples/.sessions).

require dirname(__DIR__).'/vendor/autoload.php';

use Pam\WhatsApp\Auth\LocalAuth;
use Pam\WhatsApp\Auth\LocalAuthOptions;
use Pam\WhatsApp\Client;
use Pam\WhatsApp\ClientOptions;
use Pam\WhatsApp\Event\MessageReceived;
use Pam\WhatsApp\Event\Ready;
use Pam\WhatsApp\MediaStreamOptions;

const MAX_BYTES = 100 * 1024 * 1024;

$directory = __DIR__.'/downloads';
if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
    fwrite(STDERR, "Cannot create {$directory}\n");
    exit(73);
}

$client = new Client(new ClientOptions(
    authStrategy: new LocalAuth(new LocalAuthOptions('main', __DIR__.'/.sessions')),
));

$client->onReady(static function (Ready $event): void {
    echo "Waiting for messages with media...\n";
});

$client->onMessage(static function (MessageReceived $event) use ($directory): void {
    $media = $event->message->downloadMediaStream(new MediaStreamOptions(chunkSize: 1024 * 1024));
    if ($media === null) {
        return;
    }

    // Never trust the sender's file name for the path: keep only a safe extension.
    $extension = strtolower(pathinfo($media->filename ?? '', PATHINFO_EXTENSION));
    if (preg_match('/^[a-z0-9]{1,8}$/', $extension) !== 1) {
        $extension = 'bin';
    }
    $path = sprintf('%s/%s-%s.%s', $directory, date('Ymd-His'), bin2hex(random_bytes(4)), $extension);
    $file = fopen($path, 'xb');
    if ($file === false) {
        $media->stream->close();
        fwrite(STDERR, "Cannot create {$path}\n");
        return;
    }

    $size = 0;
    $complete = true;
    foreach ($media->stream as $chunk) {
        if ($size + strlen($chunk) > MAX_BYTES) {
            $media->stream->close();
            $complete = false;
            break;
        }
        fwrite($file, $chunk);
        $size += strlen($chunk);
    }
    fclose($file);

    if (!$complete) {
        unlink($path);
        printf("Skipped %s media from %s: larger than %d bytes\n", $media->mimetype, $event->message->from, MAX_BYTES);
        return;
    }
    printf("Saved %s (%s, %d bytes) from %s\n", $path, $media->mimetype, $size, $event->message->from);
});

$client->initialize();
$client->run();
