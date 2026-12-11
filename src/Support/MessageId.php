<?php declare(strict_types=1);

namespace Junges\Kafka\Support;

use Illuminate\Support\Str;

/**
 * Generates the id of every message published, a version 4 UUID. Str::uuid() costs more than producing the message,
 * so the UUID is made from random bytes directly, unless a factory was set with Str::createUuidsUsing(), like
 * Str::freezeUuids() does in tests.
 *
 * @internal
 */
final class MessageId extends Str
{
    public static function generate(): string
    {
        if (self::$uuidFactory !== null) {
            return (string) Str::uuid();
        }

        $bytes = random_bytes(16);

        // The version and variant bits of a random UUID.
        $bytes[6] = chr(ord($bytes[6]) & 0x0F | 0x40);
        $bytes[8] = chr(ord($bytes[8]) & 0x3F | 0x80);

        $hex = bin2hex($bytes);

        return mb_substr($hex, 0, 8).'-'.mb_substr($hex, 8, 4).'-'.mb_substr($hex, 12, 4).'-'.mb_substr($hex, 16, 4).'-'.mb_substr($hex, 20);
    }
}
