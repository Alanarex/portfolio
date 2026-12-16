<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\ContactObfuscator;
use PHPUnit\Framework\TestCase;

final class ContactObfuscatorTest extends TestCase
{
    public function test_round_trip_preserves_href_and_unicode_label(): void
    {
        $payload = ContactObfuscator::encode('mailto:contact@example.test', 'Écrire à « Contact »');

        self::assertSame(
            ['h' => 'mailto:contact@example.test', 'l' => 'Écrire à « Contact »'],
            ContactObfuscator::decode($payload),
        );
    }

    public function test_payload_exposes_neither_the_address_nor_its_plain_base64(): void
    {
        $payload = ContactObfuscator::encode('mailto:contact@example.test', 'contact@example.test');

        self::assertStringNotContainsString('@', $payload);
        self::assertStringNotContainsString('contact', $payload);
        self::assertStringNotContainsString(base64_encode('contact@example.test'), $payload);
        self::assertStringNotContainsString('eyJ', $payload); // début base64 d'un objet JSON
    }

    public function test_invalid_payloads_decode_to_null(): void
    {
        self::assertNull(ContactObfuscator::decode('%%%not-base64%%%'));
        self::assertNull(ContactObfuscator::decode(strrev(base64_encode('not json'))));
        self::assertNull(ContactObfuscator::decode(strrev(base64_encode('{"h":1,"l":"x"}'))));
        self::assertNull(ContactObfuscator::decode(strrev(base64_encode('{"h":"x"}'))));
    }
}
