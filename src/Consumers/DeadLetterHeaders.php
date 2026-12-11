<?php declare(strict_types=1);

namespace Junges\Kafka\Consumers;

use Illuminate\Support\Facades\Date;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Contracts\ContextAware;
use Throwable;

/**
 * The headers added to the messages sent to the dead letter queue, describing where the message came
 * from and why it failed. Timestamps are in milliseconds since the Unix epoch, like Kafka timestamps.
 */
final class DeadLetterHeaders
{
    /** The topic the message was consumed from. */
    public const string ORIGINAL_TOPIC = 'laravel-kafka::original-topic';

    /** The partition the message was consumed from. */
    public const string ORIGINAL_PARTITION = 'laravel-kafka::original-partition';

    /** The offset of the message in its original partition. */
    public const string ORIGINAL_OFFSET = 'laravel-kafka::original-offset';

    /** The Kafka timestamp of the original message. */
    public const string ORIGINAL_TIMESTAMP = 'laravel-kafka::original-timestamp';

    /** The group of the consumer that failed to handle the message, when it has one. */
    public const string CONSUMER_GROUP = 'laravel-kafka::consumer-group';

    /** How many attempts were made to handle the message, counting the first one. */
    public const string ATTEMPTS = 'laravel-kafka::attempts';

    /** When the message was sent to the dead letter queue. */
    public const string FAILED_AT = 'laravel-kafka::failed-at';

    /** The class of the exception thrown by the handler. */
    public const string EXCEPTION_CLASS = 'laravel-kafka::exception-class';

    /** The message of the exception thrown by the handler, cut to its first 4 KB. */
    public const string EXCEPTION_MESSAGE = 'laravel-kafka::exception-message';

    /** The code of the exception thrown by the handler. */
    public const string EXCEPTION_CODE = 'laravel-kafka::exception-code';

    /**
     * Exception messages can be large, such as database errors holding a whole query. A dead letter
     * larger than "message.max.bytes" is rejected, which would stop the consumer on every attempt.
     */
    private const int MAX_EXCEPTION_MESSAGE_BYTES = 4096;

    /**
     * Build the headers of a dead letter: the headers of the original message, then the context of
     * ContextAware exceptions, then the headers above, which nothing else can overwrite.
     *
     * @internal
     *
     * @param  array<string, mixed>  $headers  The headers of the original message.
     * @return array<array-key, mixed>
     */
    public static function for(ConsumerMessage $message, Throwable $throwable, array $headers, ?string $group): array
    {
        $context = $throwable instanceof ContextAware ? self::normalizeContext($throwable->getContext()) : [];

        $deadLetterHeaders = array_filter([
            self::ORIGINAL_TOPIC => $message->getTopicName(),
            self::ORIGINAL_PARTITION => $message->getPartition(),
            self::ORIGINAL_OFFSET => $message->getOffset(),
            // Kafka reports -1 for messages without a timestamp.
            self::ORIGINAL_TIMESTAMP => $message->getTimestamp() >= 0 ? $message->getTimestamp() : null,
            self::CONSUMER_GROUP => $group,
            self::ATTEMPTS => $message->getAttempts(),
            self::FAILED_AT => Date::now()->getTimestampMs(),
            self::EXCEPTION_CLASS => $throwable::class,
            self::EXCEPTION_MESSAGE => mb_strcut($throwable->getMessage(), 0, self::MAX_EXCEPTION_MESSAGE_BYTES),
            self::EXCEPTION_CODE => $throwable->getCode(),
        ], fn (mixed $value) => $value !== null);

        // array_replace keeps numeric header names, which spreading would renumber.
        return array_replace($headers, $context, array_map(strval(...), $deadLetterHeaders));
    }

    /**
     * Keep the context entries usable as headers: string keys that are not empty, with string values.
     *
     * @return array<string, string>
     */
    private static function normalizeContext(array $context): array
    {
        return array_filter(
            $context,
            fn (mixed $value, int|string $key) => is_string($key) && $key !== '' && is_string($value),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
