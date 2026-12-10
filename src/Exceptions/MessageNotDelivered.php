<?php declare(strict_types=1);

namespace Junges\Kafka\Exceptions;

use Junges\Kafka\Events\MessageDeliveryFailed;

/**
 * Thrown, or reported, when Kafka did not deliver a published message, for instance because its topic does
 * not exist or it was not acknowledged within "message.timeout.ms". The error code is the librdkafka error
 * of its delivery report, and the failure describes the message.
 */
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
     * Get the context added to the log entry when the exception is reported. The payload is left out, as it may
     * hold personal data, and is available through the failure or the MessageDeliveryFailed event.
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
