<?php declare(strict_types=1);

namespace Junges\Kafka\Exceptions;

use Junges\Kafka\Events\MessageDeliveryFailed;

/** Thrown, or reported, when Kafka did not deliver a published message. The code is the librdkafka error of its delivery report. */
class MessageNotDelivered extends CouldNotPublishMessage
{
    public function __construct(public readonly MessageDeliveryFailed $failure)
    {
        parent::__construct(
            "Your message could not be published to [{$failure->topic}]. Delivery failed with error code {$failure->errorCode}: '{$failure->error}'",
            $failure->errorCode,
        );
    }

    /**
     * The payload is left out, as it may hold personal data.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return [
            'connection' => $this->failure->connection,
            'topic' => $this->failure->topic,
            'partition' => $this->failure->partition,
            'key' => $this->failure->key,
            'message_id' => $this->failure->messageIdentifier,
            'error_code' => $this->failure->errorCode,
        ];
    }
}
