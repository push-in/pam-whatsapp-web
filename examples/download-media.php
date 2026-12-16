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

// The sender picks the file name and the mimetype. The extension comes from a
// short list of media mimetypes, never from the file name: a name ending in
// .php or .html must not become a script if the folder is ever served.
const EXTENSIONS = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/webp' => 'webp',
    'image/gif' => 'gif',
    'video/mp4' => 'mp4',
    'audio/ogg' => 'ogg',
    'audio/opus' => 'opus',
    'audio/mpeg' => 'mp3',
    'audio/mp4' => 'm4a',
    'application/pdf' => 'pdf',
];

function extensionFor(string $mimetype): string
{
    // "audio/ogg; codecs=opus" -> "audio/ogg"
    $type = strtolower(trim(explode(';', $mimetype, 2)[0]));

    return EXTENSIONS[$type] ?? 'bin';
}

// Sender text goes to the terminal: replace control characters, so an escape
// sequence in a mimetype cannot clear the screen or forge output.
function printable(string $text): string
{
    return preg_replace('/\p{Cc}/u', '?', $text) ?? preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '';
}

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

    // Never use the sender's file name for the path.
    $path = sprintf('%s/%s-%s.%s', $directory, date('Ymd-His'), bin2hex(random_bytes(4)), extensionFor($media->mimetype));
    $file = fopen($path, 'xb');
    if ($file === false) {
        $media->stream->close();
        fwrite(STDERR, "Cannot create {$path}\n");
        return;
    }

    $size = 0;
    $complete = true;
    try {
        foreach ($media->stream as $chunk) {
            if ($size + strlen($chunk) > MAX_BYTES) {
                $media->stream->close();
                $complete = false;
                break;
            }
            fwrite($file, $chunk);
            $size += strlen($chunk);
        }
    } catch (\Throwable $e) {
        // The connection dropped mid-download: do not leave a truncated file behind.
        fclose($file);
        unlink($path);
        fwrite(STDERR, sprintf("Download of %s media from %s failed: %s\n", printable($media->mimetype), printable($event->message->from), printable($e->getMessage())));
        return;
    }
    fclose($file);

    if (!$complete) {
        unlink($path);
        printf("Skipped %s media from %s: larger than %d bytes\n", printable($media->mimetype), printable($event->message->from), MAX_BYTES);
        return;
    }
    printf("Saved %s (%s, %d bytes) from %s\n", $path, printable($media->mimetype), $size, printable($event->message->from));
});

$client->initialize();
$client->run();
