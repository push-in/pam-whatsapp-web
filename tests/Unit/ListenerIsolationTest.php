<?php

declare(strict_types=1);

namespace Pam\WhatsApp\Tests\Unit;

use Pam\WhatsApp\Bridge\BridgeEvent;
use Pam\WhatsApp\Bridge\BridgeScript;
use Pam\WhatsApp\Client;
use Pam\WhatsApp\ClientOptions;
use Pam\WhatsApp\ClientState;
use Pam\WhatsApp\DisconnectionReason;
use Pam\WhatsApp\Contract\MessageData;
use Pam\WhatsApp\Contract\Session;
use Pam\WhatsApp\Event\ListenerFailed;
use Pam\WhatsApp\Event\MessageAcknowledged;
use Pam\WhatsApp\Event\MessageReceived;
use Pam\WhatsApp\EventDispatcher;
use Pam\WhatsApp\EventType;
use Pam\WhatsApp\Exception\BridgeException;
use Pam\WhatsApp\Exception\MediaTooLargeException;
use Pam\WhatsApp\LogLevel;
use Pam\WhatsApp\Message;
use Pam\WhatsApp\MessageAck;
use Pam\WhatsApp\MessageContentType;
use Pam\WhatsApp\MessageType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An application listener that throws must not stop the client (push-in/pam-team#337), and
 * `downloadMedia($maxBytes)` refuses oversized media before it crosses to PHP.
 */
final class ListenerIsolationTest extends TestCase
{
    /** The SEG's proof of concept: the document's listener throws, the next message is still handled. */
    public function testAFailingListenerDoesNotStopTheClient(): void
    {
        $session = new IsolationFakeSession([
            self::message('attacker-document', 'attacker@c.us', hasMedia: true),
            self::message('customer-text', 'customer@c.us'),
        ]);
        $session->downloads['attacker-document'] = static fn (): never => throw new BridgeException(
            'Unable to invoke WhatsApp bridge method.',
            previous: new \RuntimeException('DevTools message exceeds 16777216 bytes.'),
        );
        $logs = [];
        $client = new Client(new ClientOptions(
            session: $session,
            logger: static function (LogLevel $level, string $message, array $context) use (&$logs): void {
                $logs[] = [$level, $message, $context];
            },
        ));
        $failures = [];
        $handled = [];
        $client->onListenerFailure(static function (ListenerFailed $failure) use (&$failures): void {
            $failures[] = $failure;
        });
        // The handler of docs/supported-features.md, without a try.
        $client->onMessage(static function (MessageReceived $event) use (&$handled): void {
            $handled[] = $event->message->from;
            if ($event->message->hasMedia) {
                $event->message->downloadMedia();
            }
        });
        $client->onMessage(static function (MessageReceived $event) use (&$handled): void {
            $handled[] = 'second listener: '.$event->message->from;
        });

        $client->initialize();
        $client->run();

        self::assertSame([
            'attacker@c.us',
            'second listener: attacker@c.us',
            'customer@c.us',
            'second listener: customer@c.us',
        ], $handled);
        self::assertSame(ClientState::Closed, $client->state, 'run() ended because the session closed, not because of the listener.');
        self::assertCount(1, $failures);
        self::assertSame(EventType::MessageReceived, $failures[0]->eventType);
        self::assertInstanceOf(BridgeException::class, $failures[0]->exception);
        $listenerLogs = array_values(array_filter($logs, static fn (array $log): bool => $log[1] === 'WhatsApp event listener failed.'));
        self::assertSame([[LogLevel::Error, 'WhatsApp event listener failed.', [
            'event' => 'MessageReceived',
            'exception' => BridgeException::class,
            'error' => 'Unable to invoke WhatsApp bridge method.',
        ]]], $listenerLogs);
    }

    public function testTheStateStaysReadyAndAFailingFailureListenerIsIgnored(): void
    {
        $session = new IsolationFakeSession([]);
        $client = Client::forSession($session);
        $client->onMessage(static fn (): never => throw new \LogicException('application bug'));
        $client->onListenerFailure(static fn (): never => throw new \RuntimeException('reporting failed too'));
        $client->initialize();

        $session->emit(new BridgeEvent(EventType::MessageReceived, self::message('m1', 'a@c.us')));

        self::assertSame(ClientState::Ready, $client->state);
    }

    public function testDeliveryListenersAreIsolatedToo(): void
    {
        $session = new IsolationFakeSession([]);
        $client = Client::forSession($session);
        $delivered = [];
        $failures = [];
        $client->onMessageDelivered(static fn (): never => throw new \LogicException('first delivery listener'));
        $client->onMessageDelivered(static function (MessageAcknowledged $event) use (&$delivered): void {
            $delivered[] = $event->message->id->serialized;
        });
        $client->onListenerFailure(static function (ListenerFailed $failure) use (&$failures): void {
            $failures[] = $failure->exception->getMessage();
        });
        $client->initialize();

        $session->emit(new BridgeEvent(EventType::MessageAcknowledged, [
            'message' => self::message('sent-1', 'me@c.us'),
            'ack' => MessageAck::Device->value,
        ]));

        self::assertSame(['sent-1'], $delivered);
        self::assertSame(['first delivery listener'], $failures);
        self::assertSame(ClientState::Ready, $client->state);
    }

    public function testWithoutLoggerOrFailureListenerTheFailureGoesToTheErrorLog(): void
    {
        $session = new IsolationFakeSession([]);
        $client = Client::forSession($session);
        $client->onMessage(static fn (): never => throw new \LogicException('nobody listens'));
        $client->initialize();
        $log = (string) tempnam(sys_get_temp_dir(), 'pam-wa-error-log-');
        $previous = ini_set('error_log', $log);
        try {
            $session->emit(new BridgeEvent(EventType::MessageReceived, self::message('m1', 'a@c.us')));
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }
        $written = (string) file_get_contents($log);
        unlink($log);

        self::assertStringContainsString('PAM WhatsApp: a MessageReceived listener failed: LogicException: nobody listens', $written);
    }

    public function testAnInvalidBridgePayloadStillFailsTheClient(): void
    {
        $session = new IsolationFakeSession([]);
        $client = Client::forSession($session);
        $client->initialize();

        try {
            $session->emit(new BridgeEvent(EventType::MessageAcknowledged, ['message' => self::message('m', 'a@c.us'), 'ack' => 'x']));
            self::fail('An invalid payload must throw.');
        } catch (BridgeException $exception) {
            self::assertSame('Unable to handle a WhatsApp bridge event.', $exception->getMessage());
        }
        self::assertSame(ClientState::Failed, $client->state);
    }

    public function testADispatcherWithoutAFailureHandlerStillPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->on(EventType::Ready, static fn (): never => throw new \LogicException('propagates'));

        $this->expectExceptionObject(new \LogicException('propagates'));
        $dispatcher->dispatch(EventType::Ready, new \stdClass());
    }

    public function testDownloadMediaRefusesWhatTheBridgeReportsAsTooLarge(): void
    {
        $session = new IsolationFakeSession([]);
        $session->downloads['big'] = static fn (): array => ['tooLarge' => true, 'size' => 12_000_000];
        $message = $this->receivedMessage($session, 'big');

        try {
            $message->downloadMedia(1_000_000);
            self::fail('The media must be refused.');
        } catch (MediaTooLargeException $exception) {
            self::assertSame([12_000_000, 1_000_000], [$exception->size, $exception->limit]);
        }
        self::assertSame([['downloadMessageMedia', ['big', 1_000_000]]], $session->invocations);
    }

    public function testDownloadMediaKeepsTheOldInvocationWithoutALimitAndChecksTheDataItGets(): void
    {
        $session = new IsolationFakeSession([]);
        $session->downloads['small'] = static fn (): array => ['mimetype' => 'image/png', 'data' => base64_encode('12345'), 'filesize' => 5];
        $message = $this->receivedMessage($session, 'small');

        self::assertSame('12345', base64_decode((string) $message->downloadMedia()?->data, true));
        self::assertSame('12345', base64_decode((string) $message->downloadMedia(5)?->data, true));
        self::assertSame(
            [['downloadMessageMedia', ['small']], ['downloadMessageMedia', ['small', 5]]],
            $session->invocations,
        );
        $this->expectExceptionObject(new MediaTooLargeException(5, 4));
        $message->downloadMedia(4);
    }

    public function testDownloadMediaRejectsANonPositiveLimit(): void
    {
        $session = new IsolationFakeSession([]);
        $message = $this->receivedMessage($session, 'any');

        $this->expectException(\InvalidArgumentException::class);
        try {
            $message->downloadMedia(0);
        } finally {
            self::assertSame([], $session->invocations);
        }
    }

    /** @return iterable<string, array{array<string, mixed>, int|null, string}> */
    public static function bridgeDownloads(): iterable
    {
        yield 'declared size above the limit' => [['size' => 2000, 'blob' => 2000], 1000, '{"tooLarge":true,"size":2000} page downloads 0 base64 0'];
        yield 'declared small, real blob above the limit' => [['size' => 10, 'blob' => 2000], 1000, '{"tooLarge":true,"size":2000} page downloads 1 base64 0'];
        yield 'no declared size, download manager above the limit' => [['size' => null, 'blob' => null, 'downloaded' => 2000], 1000, '{"tooLarge":true,"size":2000} page downloads 1 base64 0'];
        yield 'within the limit' => [['size' => 500, 'blob' => 500], 1000, '{"data":"b64:500","mimetype":"application/pdf","filename":"f.pdf","filesize":500} page downloads 1 base64 1'];
        yield 'no limit' => [['size' => 2000, 'blob' => 2000], null, '{"data":"b64:2000","mimetype":"application/pdf","filename":"f.pdf","filesize":2000} page downloads 1 base64 1'];
    }

    /**
     * Runs the bridge's real `downloadMessageMedia` branch in Node against stand-ins for the
     * WhatsApp Web modules, counting page downloads and base64 encodings.
     *
     * @param array<string, mixed> $media
     */
    #[DataProvider('bridgeDownloads')]
    public function testTheBridgeChecksTheSizeBeforeSendingAnything(array $media, ?int $limit, string $expected): void
    {
        $node = trim((string) shell_exec('command -v node'));
        if ($node === '') {
            self::markTestSkipped('Node.js is not installed.');
        }
        $source = BridgeScript::source();
        $start = strpos($source, "if (method === 'downloadMessageMedia') {");
        $end = strpos($source, "if (method === 'openMessageMediaStream') {");
        self::assertIsInt($start);
        self::assertIsInt($end);
        $branch = substr($source, $start, $end - $start);
        $script = <<<JAVASCRIPT
const media = {$this->json($media)};
const counts = { downloads: 0, base64: 0 };
const blobOf = (size) => size === null ? undefined : { size, arrayBuffer: async () => ({ byteLength: size }) };
const message = {
    size: media.size,
    mimetype: 'application/pdf',
    filename: 'f.pdf',
    mediaData: { mediaStage: 'RESOLVED' },
    mediaObject: { filehash: 'h', mediaBlob: { forceToBlob: () => blobOf(media.blob) } },
    downloadMedia: async () => { counts.downloads++; },
};
globalThis.require = (name) => ({
    WAWebMediaInMemoryBlobCache: { InMemoryMediaBlobCache: { get: () => undefined } },
    WAWebDownloadManager: { downloadManager: { downloadAndMaybeDecrypt: async () => ({ byteLength: media.downloaded }) } },
})[name];
globalThis.WWebJS = { arrayBufferToBase64Async: async (buffer) => { counts.base64++; return 'b64:' + buffer.byteLength; } };
const getMessageModel = async () => message;
(async (method, args) => {
    {$branch}
})('downloadMessageMedia', {$this->json($limit === null ? ['id'] : ['id', $limit])}).then((result) => {
    console.log(JSON.stringify(result) + ' page downloads ' + counts.downloads + ' base64 ' + counts.base64);
});
JAVASCRIPT;
        $file = (string) tempnam(sys_get_temp_dir(), 'pam-wa-bridge-').'.mjs';
        file_put_contents($file, $script);
        try {
            exec(escapeshellarg($node).' '.escapeshellarg($file).' 2>&1', $output, $status);
        } finally {
            unlink($file);
        }

        self::assertSame([0, [$expected]], [$status, $output]);
    }

    private function receivedMessage(IsolationFakeSession $session, string $id): Message
    {
        $client = Client::forSession($session);
        $received = null;
        $client->onMessage(static function (MessageReceived $event) use (&$received): void {
            $received = $event->message;
        });
        $client->initialize();
        $session->emit(new BridgeEvent(EventType::MessageReceived, self::message($id, 'sender@c.us', hasMedia: true)));
        self::assertInstanceOf(Message::class, $received);

        return $received;
    }

    /** @param array<mixed>|int|null $value */
    private function json(array|int|null $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private static function message(string $id, string $from, bool $hasMedia = false): array
    {
        return [
            'id' => $id,
            'chatId' => $from,
            'from' => $from,
            'to' => 'me@c.us',
            'body' => '',
            'fromMe' => $from === 'me@c.us',
            'timestamp' => 103,
            'type' => ($hasMedia ? MessageType::Document : MessageType::Text)->value,
            'contentType' => ($hasMedia ? MessageContentType::Media : MessageContentType::Text)->value,
            'hasMedia' => $hasMedia,
        ];
    }
}

/** Delivers queued bridge events on pump() and answers downloadMessageMedia per message id. */
final class IsolationFakeSession implements Session
{
    /** @var null|callable(BridgeEvent): void */
    private $listener = null;

    /** @var array<string, \Closure(): mixed> */
    public array $downloads = [];

    /** @var list<array{string, list<mixed>}> */
    public array $invocations = [];

    /** @param list<array<string, mixed>> $incoming */
    public function __construct(private array $incoming)
    {
    }

    public function initialize(callable $listener): void
    {
        $this->listener = $listener;
        $listener(new BridgeEvent(EventType::Ready, ['timestamp' => 101]));
    }

    public function emit(BridgeEvent $event): void
    {
        ($this->listener ?? throw new \LogicException('Fake session is not initialized.'))($event);
    }

    public function sendText(string $chatId, string $body, ?string $quotedMessageId = null): MessageData
    {
        throw new \LogicException('Not used.');
    }

    public function sendContent(string $chatId, array $content, array $options = []): MessageData
    {
        throw new \LogicException('Not used.');
    }

    public function invoke(string $method, array $arguments = []): mixed
    {
        $this->invocations[] = [$method, $arguments];
        $id = $arguments[0] ?? null;
        if ($method === 'downloadMessageMedia' && is_string($id) && isset($this->downloads[$id])) {
            return ($this->downloads[$id])();
        }
        if ($method === 'getState') {
            return 'CONNECTED';
        }

        return null;
    }

    public function pump(float $timeoutSeconds): bool
    {
        $next = array_shift($this->incoming);
        if ($next === null) {
            $this->emit(new BridgeEvent(EventType::Disconnected, ['reason' => DisconnectionReason::Logout->value]));

            return false;
        }
        $this->emit(new BridgeEvent(EventType::MessageReceived, $next));

        return true;
    }

    public function logout(): void
    {
    }

    public function close(): void
    {
    }
}
