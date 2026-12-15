<?php

declare(strict_types=1);

namespace Pam\WhatsApp\Tests\Unit;

use Pam\WhatsApp\ContactId;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ContactIdTest extends TestCase
{
    #[TestWith(['12025550100', 'c.us'])]
    #[TestWith(['12025550100-1700000000', 'g.us'])]
    #[TestWith(['123456789012345', 'lid'])]
    public function testParsesSerializedContactIds(string $user, string $server): void
    {
        $serialized = $user.'@'.$server;
        $contact = ContactId::fromSerialized($serialized);

        self::assertSame($user, $contact->user);
        self::assertSame($server, $contact->server);
        self::assertSame($serialized, $contact->serialized);
        self::assertSame($serialized, $contact->_serialized);
    }

    public function testFromValueAcceptsAStringOrAPayloadWithOnlyTheSerializedId(): void
    {
        $serialized = '12025550100@c.us';
        $expected = ContactId::fromSerialized($serialized);

        self::assertEquals($expected, ContactId::fromValue($serialized));
        self::assertEquals($expected, ContactId::fromValue(['_serialized' => $serialized]));
    }

    public function testPayloadKeepsExplicitFieldsAndTheOriginalSerializedId(): void
    {
        $contact = ContactId::fromPayload([
            'user' => '12025550100',
            'server' => 'c.us',
            '_serialized' => '123456789012345@lid',
        ]);

        self::assertSame('12025550100', $contact->user);
        self::assertSame('c.us', $contact->server);
        self::assertSame('123456789012345@lid', $contact->_serialized);
    }

    #[TestWith(['12025550100'])]
    #[TestWith(['@c.us'])]
    #[TestWith(['12025550100@'])]
    public function testRejectsMalformedContactIds(string $serialized): void
    {
        $this->expectException(\UnexpectedValueException::class);

        ContactId::fromSerialized($serialized);
    }

    #[TestWith([null])]
    #[TestWith([42])]
    #[TestWith([false])]
    public function testFromValueRejectsUnsupportedTypes(mixed $value): void
    {
        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('serialized string or an object payload');

        ContactId::fromValue($value);
    }
}
