<?php

declare(strict_types=1);

// Sends one file to a number, picking the call by file type:
//
//   pam examples/send-media.php '+55 11 99999-9999' photo.jpg [caption]
//
// .jpg/.jpeg/.png: image; .webp: sticker; .ogg/.opus/.mp3/.m4a: voice note;
// .mp4: video; anything else: document. It uses the session that
// examples/listen.php links (examples/.sessions); run that one first.

require dirname(__DIR__).'/vendor/autoload.php';

use Pam\WhatsApp\Auth\LocalAuth;
use Pam\WhatsApp\Auth\LocalAuthOptions;
use Pam\WhatsApp\Client;
use Pam\WhatsApp\ClientOptions;
use Pam\WhatsApp\Event\Ready;

/** @var list<string> $argv */
[, $number, $path] = $argv + [null, null, null];
$caption = $argv[3] ?? null;
if (!is_string($number) || !is_string($path)) {
    fwrite(STDERR, "Usage: pam examples/send-media.php <number> <file> [caption]\n");
    exit(64);
}
if (!is_file($path) || !is_readable($path)) {
    fwrite(STDERR, "Cannot read {$path}\n");
    exit(66);
}

$client = new Client(new ClientOptions(
    authStrategy: new LocalAuth(new LocalAuthOptions('main', __DIR__.'/.sessions')),
));

$client->onReady(static function (Ready $event) use ($client, $number, $path, $caption): void {
    $message = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
        'jpg', 'jpeg', 'png' => $client->sendImageToNumber($number, $path, $caption),
        'webp' => $client->sendStickerToNumber($number, $path),
        'ogg', 'opus', 'mp3', 'm4a' => $client->sendAudioToNumber($number, $path),
        'mp4' => $client->sendVideoToNumber($number, $path, $caption),
        default => $client->sendDocumentToNumber($number, $path, $caption),
    };

    printf("Sent %s as %s (message %s)\n", basename($path), $message->type->name, $message->id);
    $client->destroy();
});

$client->initialize();
$client->run();
