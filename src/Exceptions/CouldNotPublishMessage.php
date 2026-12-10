<?php declare(strict_types=1);

namespace Junges\Kafka\Exceptions;

use Junges\Kafka\Events\MessageDeliveryFailed;

class CouldNotPublishMessage extends LaravelKafkaException
{
    /** Create the exception for a flush that failed with the given librdkafka error, available through getCode(). */
    public static function withMessage(string $message, int $code): self
    {
        return new static("Your message could not be published. Flush returned with error code $code: '$message'", $code);
    }

    /** Create the exception for a message Kafka did not deliver, with the librdkafka error of its delivery report. */
    public static function deliveryFailed(MessageDeliveryFailed $failure): self
    {
        return new static(
            "Your message could not be published to [{$failure->topic}]. Delivery failed with error code {$failure->errorCode}: '{$failure->error}'",
            $failure->errorCode,
        );
    }
}
