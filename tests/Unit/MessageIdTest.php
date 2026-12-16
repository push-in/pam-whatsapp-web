<?php

declare(strict_types=1);

namespace Pam\WhatsApp\Tests\Unit;

use Pam\WhatsApp\MessageId;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MessageIdTest extends TestCase
{
    #[TestWith(['true_12025550100@c.us_ABC123', true, '12025550100@c.us', 'ABC123'])]
    #[TestWith(['false_12025550100-1700000000@g.us_DEF456', false, '12025550100-1700000000@g.us', 'DEF456'])]
    #[TestWith(['false_123456789012345@lid_GHI789', false, '123456789012345@lid', 'GHI789'])]
    #[TestWith(['ABC123', true, '12025550100@c.us', 'ABC123'])]
    public function testSerializedMessageIdsRoundTrip(string $serialized, bool $fromMe, string $remote, string $id): void
    {
        $message = MessageId::fromSerialized($serialized, $fromMe, $remote);

        self::assertSame($fromMe, $message->fromMe);
        self::assertSame($remote, $message->remote);
        self::assertSame($id, $message->id);
        self::assertSame($serialized, $message->_serialized);
        self::assertSame($serialized, (string) $message);
    }

    #[TestWith([true, '12025550100@c.us', 'true_12025550100@c.us_ABC123'])]
    #[TestWith([false, '12025550100-1700000000@g.us', 'false_12025550100-1700000000@g.us_ABC123_123456789012345@lid'])]
    public function testPayloadPreservesTheOriginalSerializedId(bool $fromMe, string $remote, string $serialized): void
    {
        $message = MessageId::fromPayload([
            'fromMe' => $fromMe,
            'remote' => $remote,
            'id' => 'ABC123',
            '_serialized' => $serialized,
        ]);

        self::assertSame($fromMe, $message->fromMe);
        self::assertSame($remote, $message->remote);
        self::assertSame('ABC123', $message->id);
        self::assertSame($serialized, $message->serialized);
        self::assertSame($serialized, $message->_serialized);
        self::assertSame($serialized, (string) $message);
    }
}
