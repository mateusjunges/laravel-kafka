<?php declare(strict_types=1);

namespace Junges\Kafka\Events;

/**
 * Dispatched when a published message could not be delivered to Kafka, for instance because its topic
 * does not exist or it was not acknowledged within "message.timeout.ms". Messages are delivered in the
 * background, so a message queued by publish() is also reported, once flushed, unless it was thrown.
 */
final readonly class MessageDeliveryFailed
{
    public function __construct(
        public string $topic,
        public int $partition,
        public ?string $key,
        public ?string $payload,
        public array $headers,
        public int $errorCode,
        public string $error,
        public ?string $messageIdentifier,
        /** The name of the connection the message was published on. */
        public ?string $connection = null,
    ) {}

    public function getMessageIdentifier(): ?string
    {
        return $this->messageIdentifier;
    }
}
