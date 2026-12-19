<div align="center">

<picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/banner-dark.svg">
  <img src=".github/assets/banner-light.svg" width="880" alt="pam-whatsapp-web: The whatsapp-web.js experience in persistent, pure PHP. No Node.js, no Puppeteer.">
</picture>

**WhatsApp Web client for PHP 8.5 that follows the `whatsapp-web.js` 1.34.7 API.**<br>
Terminal QR · persistent sessions · real-time events · media · groups · channels · calls. PAM keeps the process alive, [PAM Browser](https://github.com/push-in/pam-browser) speaks the Chrome DevTools Protocol, and this library provides the typed API: no Node.js, npm, Puppeteer or Playwright in production.

[![Packagist](https://img.shields.io/packagist/v/pushinbr/pam-whatsapp-web?label=packagist&color=f53003)](https://packagist.org/packages/pushinbr/pam-whatsapp-web)
[![Latest release](https://img.shields.io/github/v/release/push-in/pam-whatsapp-web?label=release&color=e3a008)](https://github.com/push-in/pam-whatsapp-web/releases/latest)
![PHP 8.5](https://img.shields.io/badge/php-8.5-777bb4)
[![License](https://img.shields.io/github/license/push-in/pam-whatsapp-web?color=1f6feb)](LICENSE)

[Documentation](https://pamphp.com/packages/whatsapp-web/) · [Install](#install) · [Quick example](#quick-example) · [Features](#whats-included) · [Compatibility](#compatibility) · [Safety](#responsible-use) · [Cookbook](docs/supported-features.md) · [Discussions](https://github.com/push-in/pam-whatsapp-web/discussions)

</div>

<a id="install"></a>
## <picture><img src=".github/assets/icons/terminal.svg" width="22" height="22" alt=""></picture> Install

Create a PAM project and add the library:

```sh
pam init my-whatsapp --template raw
cd my-whatsapp
pam composer require pushinbr/pam-whatsapp-web
```

Chrome or Chromium must be installed on the host. No JavaScript runtime is required. New to PAM? Install it from [push-in/pam](https://github.com/push-in/pam#install) and run `pam doctor` first.

<a id="quick-example"></a>
## <picture><img src=".github/assets/icons/code.svg" width="22" height="22" alt=""></picture> Quick example

Create `listen.php`:

```php
<?php

declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';

use Pam\WhatsApp\Auth\LocalAuth;
use Pam\WhatsApp\Auth\LocalAuthOptions;
use Pam\WhatsApp\Client;
use Pam\WhatsApp\ClientOptions;
use Pam\WhatsApp\Event\MessageReceived;
use Pam\WhatsApp\Event\QrCodeReceived;
use Pam\WhatsApp\Event\Ready;
use Pam\WhatsApp\TerminalQrCode;

$client = new Client(new ClientOptions(
    authStrategy: new LocalAuth(new LocalAuthOptions(
        clientId: 'main',
        dataPath: __DIR__.'/.sessions',
    )),
));

$client->onQrCode(static function (QrCodeReceived $event): void {
    echo "\n\nOpen WhatsApp > Linked devices > Link a device\n\n";
    echo TerminalQrCode::render($event->code), "\n";
});

$client->onReady(static function (Ready $event): void {
    echo "\n\n✓ WhatsApp connected. Waiting for messages...\n";
});

$client->onMessage(static function (MessageReceived $event): void {
    $message = $event->message;
    $body = $message->body !== '' ? $message->body : '['.$message->type->name.']';
    // Other people write the text: drop control characters (terminal escapes).
    $body = preg_replace('/\p{Cc}/u', '?', $body) ?? '';

    printf("[%s] %s: %s\n", date('H:i:s', $message->timestamp), $message->from, $body);
});

$client->initialize();
$client->run();
```

Run it with `pam listen.php`. On the first run, a scannable QR code appears in the terminal. After scanning, the client connects automatically and starts printing inbound messages. Authentication is stored in `.sessions/`; subsequent runs restore the session without another QR code. Never publish this directory or share its contents; add `.sessions/` to your `.gitignore`.

> The complete runnable program is available at [`examples/listen.php`](examples/listen.php).

<a id="platform-support"></a>
## <picture><img src=".github/assets/icons/grid.svg" width="22" height="22" alt=""></picture> Platform support

| Platform | Support | Notes |
| --- | --- | --- |
| PAM runtime host | Chrome or Chromium installed | Driven through [PAM Browser](https://github.com/push-in/pam-browser) (`pushinbr/pam-browser` `^1.0`) |
| PHP | 8.5+ | `ext-mbstring`; from `composer.json` |
| whatsapp-web.js | 1.34.7 | Reference commit `942d236`, from `api-matrix.json` |

<a id="whats-included"></a>
## <picture><img src=".github/assets/icons/sparkle.svg" width="22" height="22" alt=""></picture> What's included

| Area | Features |
|---|---|
| Session | QR, pairing code, `LocalAuth`, `RemoteAuth`, reconnection, and session conflict handling |
| Messages | text, replies, editing, deletion, forwarding, reactions, mentions, and read receipts |
| Media | images, audio, video, documents, stickers, thumbnails, and streaming downloads |
| Conversations | contacts, private chats, groups, participants, invites, and membership requests |
| Content | locations, polls, contacts, contact lists, scheduled events, and legacy buttons/lists |
| WhatsApp | presence, connection state, calls, channels, labels, business profiles, products, and orders |
| API | typed objects, integer-backed enums, immutable events, PHPStan level 9, and an automated parity matrix |

<a id="common-tasks"></a>
## <picture><img src=".github/assets/icons/chat.svg" width="22" height="22" alt=""></picture> Common tasks

#### Reply to a message

```php
$client->onMessage(static function (MessageReceived $event): void {
    if ($event->message->body === '!ping') {
        $event->message->reply('pong 🟢');
    }
});
```

#### Send messages and manage chats

```php
$client->sendMessage('15551234567@c.us', 'Hello directly from PHP!');
$client->sendPresenceAvailable();
$client->archiveChat($chatId);
$client->muteChat($chatId, new DateTimeImmutable('+1 hour'));
$contact = $client->getNumberId('5511999999999');
```

For unsaved contacts, pass any human-readable international number. The client
normalizes it, verifies that it is registered, resolves its current WhatsApp ID,
and sends the message:

```php
use Pam\WhatsApp\RetryOptions;

$message = $client->sendMessageToNumber(
    '+55 (11) 99999-9999',
    "Hello!\nThis message has two lines.",
    retry: new RetryOptions(maxAttempts: 3),
);
```

Retries are opt-in because retrying an ambiguous send failure can produce a
duplicate. The default is one attempt.

#### Send media with one call

```php
$client->sendImageToNumber('+55 11 99999-9999', __DIR__.'/photo.jpg', 'Photo caption');
$client->sendAudioToNumber('+55 11 99999-9999', __DIR__.'/voice.ogg');
$client->sendDocumentToNumber('+55 11 99999-9999', __DIR__.'/invoice.pdf');
$client->sendStickerToNumber('+55 11 99999-9999', __DIR__.'/sticker.webp', 'Pack name', 'Author');
```

> [`examples/send-media.php`](examples/send-media.php) picks the call by file type: `pam examples/send-media.php '+55 11 99999-9999' photo.jpg 'Photo caption'`.

#### Observe delivery

```php
$client->onMessageSent(fn ($event) => printf("Sent: %s\n", $event->message->id));
$client->onMessageDelivered(fn ($event) => printf("Delivered: %s\n", $event->message->id));
$client->onMessageRead(fn ($event) => printf("Read: %s\n", $event->message->id));
$client->onMessageFailed(fn ($event) => printf("Failed: %s\n", $event->message->id));
```

These convenience events are derived from the typed upstream acknowledgement
event. `on(EventType::MessageAcknowledged, ...)` remains available unchanged.

#### Reconnection, diagnostics, and logs

```php
use Pam\WhatsApp\ClientOptions;
use Pam\WhatsApp\LogLevel;

$client = new Client(new ClientOptions(
    autoReconnect: true,
    reconnectMaxAttempts: 5,
    reconnectDelayMs: 1_000,
    logger: static function (LogLevel $level, string $message, array $context): void {
        fwrite(STDERR, sprintf("[%s] %s %s\n", $level->name, $message, json_encode($context)));
    },
));

$diagnostics = $client->diagnoseSession();
if (!$diagnostics->healthy()) {
    var_dump($diagnostics);
}
```

Automatic reconnect is disabled by default to preserve existing production
behavior. Logout and QR retry exhaustion are never reconnected automatically.
`Client::reconnect()` is available after a closed or failed session.

If WhatsApp Web does not load the bridge within `authenticationTimeoutSeconds`,
`initialize()` throws a `BridgeException` that says what the page looked like:
its URL, `document.readyState` and the bridge's install state, in the message and
in `diagnostics()`, with the browser's timeout as `getPrevious()`. The same
diagnostics go to the logger at `Debug` level; they are not printed.

#### Download large media without exhausting memory

Anyone who can message the account decides how large a received file is.
`downloadMedia()` brings the whole file, base64-encoded, in a single DevTools
message and keeps it in memory; use it for files you know are small. For
media from other people, use `downloadMediaStream()`, which reads the file in
chunks:

```php
use Pam\WhatsApp\MediaStreamOptions;

$media = $message->downloadMediaStream(new MediaStreamOptions(
    chunkSize: 1024 * 1024,
));

if ($media !== null) {
    $received = 0;
    foreach ($media->stream as $chunk) {
        $received += strlen($chunk);
        if ($received > 100 * 1024 * 1024) {
            $media->stream->close(); // stop at your own limit
            break;
        }
        // Persist or forward each binary chunk.
    }
}
```

> [`examples/download-media.php`](examples/download-media.php) saves every received file this way, under a name it picks itself with an extension from a short list of media mimetypes (anything else is `.bin`), stops at 100 MiB, and deletes the partial file when the download is cut short or fails midway.

For small files, `downloadMedia(maxBytes: $bytes)` throws
`MediaTooLargeException` for larger media without transferring it: the size the
sender declared is checked before the download, and the real size before the
file is sent to PHP.

#### Send media from a URL

```php
use Pam\WhatsApp\MessageMedia;

$media = MessageMedia::fromUrl('https://example.com/photo.jpg');
$client->sendMessage('15551234567@c.us', $media);
```

`fromUrl()` downloads on the server, so a URL that comes from a user (a
`!sticker <url>` command, a link in a message) must not reach your internal
network. By default it only connects to public addresses: it resolves the
host once, refuses it if any address is loopback, private, link-local
(including the cloud metadata address `169.254.169.254`), CGNAT, unspecified,
multicast or reserved, and connects to the addresses it checked. Every
redirect is checked the same way and must stay on HTTP or HTTPS. A refusal
throws `RuntimeException('Media URL destination is not a public address.')`.
The address rules are those of `nimbus-notifications-webhook`.

The download stops at 16 MiB, WhatsApp's media limit; set
`reqOptions: ['size' => $bytes]` for another limit, or `0` for none.

It also has a 30-second deadline, redirects included: connecting, the TLS
handshake, sending the request, the response headers and the body share it,
so a server that sends one byte at a time cannot hold the worker. Past it,
`fromUrl()` throws `RuntimeException('Media download timed out.')`. Set
`reqOptions: ['timeout' => $seconds]` for another deadline. Looking up each
host name is not part of it: that waits on the system resolver, within its
own timeouts (`/etc/resolv.conf`).

Credentials you pass in `reqOptions['headers']` stay on the URL's origin. A
redirect to another scheme, host or port (an https to http downgrade
included) drops `Authorization`, `Proxy-Authorization` and `Cookie`, in any
letter case, for that hop and every later one, even if a later redirect
comes back, as curl (without `--location-trusted`), Guzzle and node-fetch do.
Other headers, such as `Accept`, are sent to every hop.

To download from your own network, opt out. This is unsafe when users choose
the URL:

```php
use Pam\WhatsApp\MediaFromURLOptions;

MessageMedia::fromUrl($internalUrl, new MediaFromURLOptions(allowPrivateNetwork: true));
```

Downloads through the page (`client:`) use the browser's `fetch`, where CORS
and Private Network Access apply instead.

#### Listener failures

An exception thrown by one of your listeners does not stop the client. It is
logged through `ClientOptions::logger` (or `error_log()` when there is no logger
and no failure listener), reported to `onListenerFailure()`, and the next
listeners and events still run; the client state does not change:

```php
use Pam\WhatsApp\Event\ListenerFailed;

$client->onListenerFailure(static function (ListenerFailed $failure): void {
    error_log((string) $failure->exception); // or send it to your error tracker
});
```

<a id="supported-features"></a>
## <picture><img src=".github/assets/icons/star.svg" width="22" height="22" alt=""></picture> Upstream supported-feature status

Every feature currently marked ✅ in the upstream `whatsapp-web.js` README is
represented by the typed PHP API: Multi Device, send/receive messages, all
listed media formats, stickers, contact cards, locations, replies, group
administration, mentions, chat mute, contact block, contact/profile operations,
status, reactions, polls, and channels.

Buttons and list messages are deprecated and marked ❌ upstream. Their PHP types
remain for source compatibility, but successful delivery is not guaranteed.
Communities are marked 🔜 upstream and are not advertised as a completed
feature here.

A working PHP example for every row of the upstream Supported features table is in the **[supported-feature cookbook](docs/supported-features.md)**; the machine-readable mapping is [`supported-features.json`](supported-features.json).

<a id="compatibility"></a>
## <picture><img src=".github/assets/icons/flask.svg" width="22" height="22" alt=""></picture> Compatibility

The current release tracks `whatsapp-web.js` `1.34.7` at reference commit
`942d236a11ad68807308b058303ba5256915979c`. Coverage is auditable in
[`api-matrix.json`](api-matrix.json): **81 symbols + 670 members, 751/751 strict
contracts**.

```bash
pam composer parity:gate
pam composer test
pam composer analyse
```

Live certification is split between an unauthenticated QR smoke test and an
authenticated suite with explicit mutation guards. See
[`CERTIFICATION.md`](CERTIFICATION.md).

<a id="architecture"></a>
## <picture><img src=".github/assets/icons/layers.svg" width="22" height="22" alt=""></picture> Architecture

```text
your PHP code
      │
      ▼
PAM WhatsApp Web ── typed events and objects
      │
      ▼
PAM Browser ─────── Chrome DevTools Protocol
      │
      ▼
Chrome / Chromium ─ WhatsApp Web
```

<a id="responsible-use"></a>
## <picture><img src=".github/assets/icons/shield.svg" width="22" height="22" alt=""></picture> Responsible use

This is an unofficial, community-maintained library. WhatsApp may change its
internal modules without notice and may restrict or block accounts that violate
its terms. Avoid spam and abusive automation. For officially supported
integrations and critical workloads, use Meta's WhatsApp Business Platform.

<a id="docs"></a>
## <picture><img src=".github/assets/icons/book.svg" width="22" height="22" alt=""></picture> Docs

- [Supported-feature cookbook](docs/supported-features.md)
- [Contributing and local checks](CONTRIBUTING.md)
- [Certification](CERTIFICATION.md)
- [Release process](RELEASE.md)
- [Changelog](CHANGELOG.md)
- [Report an issue](https://github.com/push-in/pam-whatsapp-web/issues)

<a id="evaluated-packages"></a>
## Evaluated packages

Checked on Packagist on 2026-12-10 for the `fromUrl()` address checks
(downloads: total / last month).

| Package | Downloads | License | Latest | Decision |
| --- | --- | --- | --- | --- |
| `mlocati/ip-lib` | 9.6M / 673k | MIT | 1.22.3 (2026-11-27) | **Used** to classify resolved addresses. No dependencies, releases through 2026, no advisories. `getRangeType()` covers loopback, RFC 1918, link-local, ULA, CGNAT, unspecified, multicast, reserved and IPv4-mapped IPv6. NAT64 (`64:ff9b::/96`) is checked by its embedded IPv4 address, and host names that URL parsers read as IPv4 (`127.1`, `0177.0.0.1`) are refused. The same choice as `nimbus-notifications-webhook`. |
| `craftcms/url-validator` | 810k | MIT | 1.2.0 (2026-10-09) | Not used: it validates a URL, but the download would resolve the host again (DNS rebinding), and redirects need a check per hop anyway. |
| `j0k3r/safecurl`, `fin1te/safecurl` | 173k, 27k | MIT | 3.0.1 (2022), 1.1 (2014) | Not used: no release for years, and they require ext-curl, which this package does not. |
| `rasuvaeff/pinned-http-client` | 655 | BSD-3-Clause | 1.2.1 (2026-11-27) | Not used: few users, and it pulls Guzzle and PSR-18 into a package that downloads with PHP streams. |

<a id="contributing"></a>
## Contributing

Issues labelled [good first issue](https://github.com/push-in/pam-whatsapp-web/labels/good%20first%20issue)
are scoped for a first pull request. Run `composer test` and `composer analyse`
before opening one; questions go to
[Discussions](https://github.com/push-in/pam-whatsapp-web/discussions). If the
library is useful to you, a star helps other PHP developers find it.

<a id="pam-ecosystem"></a>
## <picture><img src=".github/assets/icons/plug.svg" width="22" height="22" alt=""></picture> Part of the PAM ecosystem

<p align="center"><picture>
  <source media="(prefers-color-scheme: dark)" srcset=".github/assets/pam-wordmark-dark.svg">
  <img src=".github/assets/pam-wordmark-light.svg" height="56" alt="PAM">
</picture></p>

PAM runs PHP natively on servers, desktops and phones. This repository is one piece of it.

| [**PAM**](https://github.com/push-in/pam) | [**PAM Desktop**](https://github.com/push-in/pam-desktop) | [**PAM Native**](https://github.com/push-in/pam-native) | [**Ecosystem**](https://github.com/push-in/pam#ecosystem) |
| --- | --- | --- | --- |
| the runtime and CLI | native desktop apps in PHP | native Android and iOS apps in PHP | every official package and plugin |

<sub>Docs: [pamphp.com](https://pamphp.com/introduction/) · [Issues](https://github.com/push-in/pam-whatsapp-web/issues)</sub>

<p align="center"><sub>Open source under the <a href="LICENSE">Apache License 2.0</a>: use, modify and distribute it, including commercially · Made in Brazil by Pushin</sub></p>
