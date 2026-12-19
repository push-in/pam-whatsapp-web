# Changelog

All notable changes to PAM WhatsApp Web will be documented here.

## Unreleased

### Changed

- When the WhatsApp Web bridge does not come up within `authenticationTimeoutSeconds`,
  `Client::initialize()` (and `BrowserSession::initialize()`) now throws a `BridgeException`
  instead of the browser's `ProtocolException`. The page URL, its `readyState` and the
  bridge's install state are in the message and in `BridgeException::diagnostics()`, and the
  original exception is its `previous`. They also go to `ClientOptions::logger` at `Debug`
  level. Since 1.2.1 these diagnostics were printed to the process's standard error as
  `[DEBUG]` lines, mixed into the output of a CLI and into a server's log without level or
  context; nothing is written there any more, and the page title is no longer read. Code that
  caught `Pam\Browser\Exception\ProtocolException` around `initialize()` should catch
  `BridgeException` (or `WhatsAppException`) and read `getPrevious()`.

## 1.4.0 - 2026-12-16

### Added

- `examples/send-media.php` sends a file to a number with the call that matches its type
  (image, sticker, voice note, video or document), and `examples/download-media.php` saves
  received media chunk by chunk with `downloadMediaStream()`, under a name it picks itself
  and up to 100 MiB per file. A download that is cut short or fails midway (for example
  when the bridge disconnects) is deleted instead of left as a truncated file. The extension comes from a short list of media mimetypes,
  never from the sender's file name, so a `.php` or `.html` name is saved as `.bin`. The
  README's "Send media" and "Download large media" snippets link to them.

### Security

- `examples/listen.php`, `examples/download-media.php`, the README quick start and the
  "Receive messages" snippet of `docs/supported-features.md` replace control characters in
  text that other people send (message body, sender, mimetype) before printing it, so an
  escape sequence cannot clear the terminal or forge output.

## 1.3.2 - 2026-12-10

### Security

- `MessageMedia::fromUrl()` has a deadline for the whole download (CWE-400). Its 30-second
  `timeout` was the HTTP stream's timeout, which applies to each read: a server that sent one
  byte every 29 seconds, in the headers or the body, held the call (and the worker or the
  `Client` loop) for as long as it wanted, through up to 10 redirects. Connecting, the TLS
  handshake, sending the request, the response headers and the body now share one monotonic
  deadline across every hop, and the download throws
  `RuntimeException('Media download timed out.')` when it passes. `reqOptions: ['timeout' =>
  $seconds]` sets it (30 by default). Each hop is the same HTTP/1.0 request as before, now
  sent over a socket the downloader reads itself; `Transfer-Encoding: chunked` answers are
  decoded.
- `MessageMedia::fromUrl()` no longer sends credentials to another origin on a redirect
  (CWE-522, the class of CVE-2022-0235 in node-fetch). The headers of `reqOptions['headers']`
  went to every hop, so an `Authorization` or `Cookie` meant for your API reached whatever
  host a `302` from it (or an open redirect on it) pointed to. A redirect to another scheme,
  host or port, an https to http downgrade included, now drops `Authorization`,
  `Proxy-Authorization` and `Cookie` (any letter case) for that hop and every later one, as
  curl without `--location-trusted`, Guzzle and node-fetch do. Other headers still follow,
  and redirects within the origin keep the credentials. The browser-side download
  (`MediaFromURLOptions::$client`) goes through the browser's `fetch()`, which drops
  `Authorization` on a cross-origin redirect (Chromium 119 and later) and never sends a
  `Cookie` or `Proxy-Authorization` a script sets.

## 1.3.1 - 2026-12-10

### Security

- Converting a video into a sticker (`sendMediaAsSticker`, `Client::sendSticker*()`) can
  no longer hang for good. `StickerFormatter` read FFmpeg's stdout to the end and only
  then its stderr, both through pipes. A video that made FFmpeg write more than 64 KiB
  of errors, even with `-loglevel error`, filled the stderr pipe, and both FFmpeg and the
  PHP process waited forever. A crafted 181 KB video from any contact writes about 5.6 MB
  of errors. Each attempt also left an `ffmpeg` process and a `pam-sticker-*` directory
  behind. FFmpeg's output now goes to `/dev/null` and its errors to a file in the private
  temporary directory, so no pipe can fill up. That file is capped: past 1 MiB of errors
  (`StickerFormatter::ERROR_LOG_MAX_BYTES`), FFmpeg is stopped and the conversion fails. A
  crafted video writes about 31 times its size in errors, up to 320 MB for a 16 MB message,
  often into a tmpfs. Real videos write a few lines.
- A conversion has a deadline: `ClientOptions::$ffmpegTimeoutSeconds`, 60 s by default
  (the second argument of `StickerFormatter`). Past it, FFmpeg is killed and reaped and a
  `RuntimeException` is thrown. The temporary directory is removed on success, failure
  and timeout.
- The exception of a failed conversion carries at most the last 4 KiB of FFmpeg's errors,
  in whole lines and without control characters. It used to carry all of them (several
  MB from the crafted video) into the application's logs.

## 1.3.0 - 2026-12-10

### Security

- An exception thrown by an application listener no longer stops the client.
  Before, `Client::run()` ended with `BridgeException`, the client stayed
  `Failed`, and only `reconnect()` (a new browser) brought it back: any contact
  could do that again and again by sending a document too large to download, with
  the media example of the docs. Each listener now runs on its own: its
  exception is logged (`ClientOptions::logger`, or `error_log()` without a
  logger or failure listener), reported to the new `Client::onListenerFailure()`
  as `Event\ListenerFailed`, and the next listeners and events still run. Only
  failures of the bridge itself (an invalid payload) mark the client `Failed`.
  This includes the delivery listeners (`onMessageSent()` and the rest).
- `Message::downloadMedia(?int $maxBytes = null)`: with a limit, larger media
  throws `Exception\MediaTooLargeException` (`size`, `limit`) without being
  transferred. The bridge checks the size the sender declared before the
  download and the real size before encoding the file for PHP.

**Upgrade note:** an application that relied on a listener exception to stop
`run()` calls `$client->destroy()` instead, or rethrows from its own code
outside the listener. `EventDispatcher` used on its own still propagates
listener exceptions.

## 1.2.3 - 2026-12-10

### Security

- `MessageMedia::fromUrl()` no longer downloads from internal addresses (SSRF).
  It resolves the host once, refuses loopback, private, link-local (cloud
  metadata), CGNAT, unspecified, multicast and reserved addresses, connects to
  the checked addresses, and checks every redirect, which must stay on HTTP or
  HTTPS. Before, a URL from a user could read internal services and send the
  answer back through WhatsApp, also through a redirect.
  **Upgrade note:** to download from your own network, pass
  `new MediaFromURLOptions(allowPrivateNetwork: true)`; it is unsafe when users
  choose the URL.
- `fromUrl()` stops downloading at 16 MiB by default, counted while it reads
  (and from `Content-Length`). Before, there was no limit, and a large or
  endless response ended the worker with a memory fatal error. An explicit
  `reqOptions['size']` still applies; `0` means no limit.
- `StickerFormatter::formatVideo()` keeps its FFmpeg input and output in a
  private directory (mode 0700, random name). The output used to have a
  predictable name in the shared temp directory, where another local user could
  plant a symlink for FFmpeg to overwrite.
- New dependency: `mlocati/ip-lib` (MIT, no dependencies), to classify
  addresses.

## 1.2.2 - 2026-12-09

- Require `pushinbr/pam-browser` ^1.0.4. With 1.0.3 and older, which `^1.0`
  still allowed, a received file larger than the `memory_limit` allows could
  stall the DevTools connection or end the process with Chrome left running;
  1.0.4 turns it into an exception and closes Chrome after a fatal error.
- The README recommends `downloadMediaStream()` for media from other people:
  `downloadMedia()` holds the whole file in memory.

## 1.2.1 - 2026-12-08

- Reject phone numbers with a leading zero with a clear error instead of an
  opaque `InvalidWidError` from WhatsApp Web, since a country code never starts
  with zero.
- Wait for WhatsApp Web core modules before installing the bridge, and report
  the installation error in the exception.
- When the bridge does not come up within the authentication timeout, write
  the page URL, title, ready state and bridge state to STDERR as `[DEBUG]`
  lines before rethrowing. Page text is never included, since it can hold chat
  content.
- `.gitignore` covers `.sessions/` and `.wwebjs_auth/` at any depth, and the
  README asks applications to ignore their session directory: it holds an
  authenticated WhatsApp session.
- CI runs the tests, PHPStan and the API parity check on PHP 8.5 and 8.6 for
  every push and pull request; `composer analyse` passes again.
- Documentation links point to pamphp.com.

This patch was not re-certified against an authenticated account: the API
mapping did not change, so the 751/751 parity of 1.2.0 stands. The QR flow
(`composer test:integration`) and the contract suite pass.

## 1.2.0 - 2026-08-26

- Add a complete README cookbook with a working PHP example for every row in
  the upstream Supported features table.
- Add `supported-features.json` and a release gate that maps all 32 upstream
  rows to real PHP APIs and documentation examples.
- Add the `sendVideoToNumber()` convenience helper, including GIF-style video
  sending through typed options.
- Preserve truthful upstream statuses for deprecated Buttons/Lists and planned
  Communities support.

## 1.1.0 - 2026-08-26

- Add normalized unsaved-contact delivery through `sendMessageToNumber()`.
- Add one-call image, audio, document, and sticker helpers.
- Add opt-in bounded retries with contextual `OperationException` failures.
- Add simplified sent, delivered, read, and failed acknowledgement listeners.
- Add opt-in deferred browser reconnection, explicit reconnect, structured
  logging, and typed session diagnostics.
- Preserve all existing APIs and default runtime behavior.
- Document the exact upstream supported-feature boundary, including deprecated
  buttons/lists and the upstream communities limitation.

## 1.0.2 - 2026-08-25

- Add `TerminalQrCode`, a compact half-block renderer that cuts terminal QR
  output to roughly half the previous width and height.
- Simplify the quick-start example to one QR rendering call with no visible
  ANSI escape sequences.

## 1.0.1 - 2026-08-25

- Translate the complete public documentation and terminal listener example to
  English.
- Simplify terminal output by using ordinary line breaks instead of screen
  clearing control sequences.

## 1.0.0 - 2026-08-25

- Add a pure PHP 8.5+ WhatsApp Web client running on PAM without Node.js,
  Puppeteer, or Playwright.
- Control Chrome and Chromium directly through `pushinbr/pam-browser` and CDP.
- Pin compatibility to `whatsapp-web.js` 1.34.7 main commit
  `942d236a11ad68807308b058303ba5256915979c`.
- Map all 81 public symbols and 670 public members in a machine-readable parity
  matrix.
- Add typed authentication, messages, media, chats, contacts, groups, channels,
  calls, polls, commerce payloads, scheduled events, and all public events.
- Add lazy chunked `downloadMediaStream()` parity and media metadata contracts.
- Support commands issued directly from event callbacks by safely routing
  nested CDP responses.
- Add deterministic and authenticated certification runners whose union covers
  all 751 matrix entries.
- Add PHPStan level 9, PHPUnit, bridge, legacy, parity, and certification gates.
- Add a scan-ready terminal QR example with persistent authentication and live
  inbound message output.
