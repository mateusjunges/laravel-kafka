---
title: Configuring consumer options
weight: 6
---

The consumer builder, returned by `Kafka::consumer()`, offers the following configuration options. Options shared by every consumer of a Kafka cluster belong in the [connection configuration](../advanced-usage/connections.md) instead.

```+parse
<x-sponsors.request-sponsor/>
```

### Configuring a dead letter queue
In kafka, a Dead Letter Queue (or DLQ), is a simple kafka topic in the kafka cluster which acts as the destination for messages that were not
able to make it to the desired destination due to some error.

To create a `dlq` in this package, you can use the `withDlq` method. If you don't specify the DLQ topic name, it will be created based on the topic you are consuming,
adding the `-dlq` suffix to the topic name.

Failed messages are published to the dead letter queue with the producer options of the consumer connection, and flushed right away. If the dead letter queue can't be reached, the consumer stops without committing the offset of the message, so it is not lost.

Without a dead letter queue, the consumer stops when a message fails, without committing its offset. See [handling failed messages](handling-failed-messages.md) for the available options.

```php
$consumer = \Junges\Kafka\Facades\Kafka::consumer()->subscribe('topic')->withDlq();

//Or, specifying the dlq topic name:
$consumer = \Junges\Kafka\Facades\Kafka::consumer()->subscribe('topic')->withDlq('your-dlq-topic-name')
```

Messages are published to the dead letter queue with their original payload, key and headers, and with headers describing where they came from and why they failed. Their names are available as constants of `Junges\Kafka\Consumers\DeadLetterHeaders`:

| Header | Constant | Value |
| --- | --- | --- |
| `laravel-kafka::original-topic` | `ORIGINAL_TOPIC` | The topic the message was consumed from. |
| `laravel-kafka::original-partition` | `ORIGINAL_PARTITION` | The partition the message was consumed from. |
| `laravel-kafka::original-offset` | `ORIGINAL_OFFSET` | The offset of the message in that partition. |
| `laravel-kafka::original-timestamp` | `ORIGINAL_TIMESTAMP` | The Kafka timestamp of the message, in milliseconds since the Unix epoch, when it has one. |
| `laravel-kafka::consumer-group` | `CONSUMER_GROUP` | The group of the consumer, when it has one. |
| `laravel-kafka::attempts` | `ATTEMPTS` | How many attempts were made to handle the message, counting the first one. |
| `laravel-kafka::failed-at` | `FAILED_AT` | When the message was sent to the dead letter queue, in milliseconds since the Unix epoch. |
| `laravel-kafka::exception-class` | `EXCEPTION_CLASS` | The class of the exception thrown by the handler. |
| `laravel-kafka::exception-message` | `EXCEPTION_MESSAGE` | The message of the exception, cut to its first 4 KB, so a long message, such as a database error holding a whole query, can't make the dead letter too large to publish. |
| `laravel-kafka::exception-code` | `EXCEPTION_CODE` | The code of the exception. |

Header values are strings, so the numbers are sent as strings. A consumer of the dead letter queue can read them to find, or to reprocess, the original message:

```php
use Junges\Kafka\Consumers\DeadLetterHeaders;

$headers = $message->getHeaders();

$topic = $headers[DeadLetterHeaders::ORIGINAL_TOPIC];
$offset = (int) $headers[DeadLetterHeaders::ORIGINAL_OFFSET];
```

#### Adding context metadata to dead letter queue

Sometimes you need additional information (context) in dead letter queue messages. To add custom headers to them, such as ids or correlation keys, throw an exception that implements the `Junges\Kafka\Contracts\ContextAware` interface. The headers of the dead letter are, in order:

- The headers of the original message.
- The context of the exception, which overwrites original headers with the same name.
- The headers listed above, which the context can't overwrite.

Example custom exception:

```php
use Junges\Kafka\Contracts\ContextAware;
use RuntimeException;
use Throwable;

class OrderProcessingException extends RuntimeException implements ContextAware
{
    public function __construct(
        private array $context,
        string $message = 'Order processing failed',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    public function getContext(): array
    {
        return $this->context;
    }
}
```

Using it inside a consumer handler:

```php
$consumer = \Junges\Kafka\Facades\Kafka::consumer()
    ->subscribe('orders')
    ->withDlq()          // DLQ topic will default to "orders-dlq"
    ->withHandler(function($message) {
        $payload = $message->getBody();

        // Simulate failure
        throw new OrderProcessingException([
            'x-order-id' => (string)($payload['order_id'] ?? 'unknown'),
            'x-user-id' => (string)($payload['user_id'] ?? 'unknown'),
        ]);
    })
    ->build();

$consumer->consume();
```

The dead letter then has the `x-order-id` and `x-user-id` headers, next to the ones listed above.

```+parse
<x-docs.tip title="Hot tip!">
Context values must be strings. Entries whose key is empty or not a string, or whose value is not a string, are ignored.
</x-docs.tip>
```

### Commit modes: Auto vs Manual
The package supports two commit modes for controlling when message offsets are committed to Kafka. Both deliver every message at least once, since failed messages are never committed unless they are sent to a dead letter queue or skipped on purpose.

#### Auto Commit (Default)
With auto commit, the offset of each message is stored after your handler processes it, and librdkafka commits the stored offsets in the background. This is the default and simplest mode:

```php
$consumer = \Junges\Kafka\Facades\Kafka::consumer()
    ->withHandler(function ($message, $consumer) {
        // Process your message. Its offset is stored once the handler returns.
    });
```

The `auto_commit` key of the connection defines whether consumers use auto commit, and `withAutoCommit()` overrides it for a single consumer.

#### Manual Commit
With manual commit, the handler decides when offsets are committed, by calling the `commit` or `commitAsync` methods of the consumer:

```php
$consumer = \Junges\Kafka\Facades\Kafka::consumer()
    ->withAutoCommit(false)
    ->withHandler(function ($message, $consumer) {
        processMessage($message);

        $consumer->commit($message);
    });
```

Let exceptions propagate from the handler. Catching the exception of a failed message without rethrowing it makes the consumer move on as if it was processed.

See the [manual commit guide](../advanced-usage/manual-commit.md) for the available commit methods and patterns.

### Stopping after a number of messages or seconds
If you want to consume a limited amount of messages, use the `stopAfterMessages` method, and to consume for a limited amount of time, use the `stopAfterSeconds` method:

```php
$consumer = \Junges\Kafka\Facades\Kafka::consumer()->stopAfterMessages(100);

$consumer = \Junges\Kafka\Facades\Kafka::consumer()->stopAfterSeconds(3600);
```

Both must be at least 1. The messages and the time are counted again each time `consume()` is called, as is the number returned by `consumedMessagesCount()`.

To stop once there are no messages left, see [stopping the consumer when there are no messages left](../advanced-usage/stop-consumer-after-last-message.md).

### Setting Kafka configuration options
To set configuration options, you can use two methods: `withOptions`, passing an array of option and option value or, using the `withOption method and
passing two arguments, the option name and the option value.

```php
$consumer = \Junges\Kafka\Facades\Kafka::consumer()
    ->withOptions([
        'option-name' => 'option-value'
    ]);
// Or:
$consumer = \Junges\Kafka\Facades\Kafka::consumer()
    ->withOption('option-name', 'option-value');
```

### Configuration callbacks
librdkafka reports some information through callbacks, which you can register on the consumer builder:

```php
$consumer = \Junges\Kafka\Facades\Kafka::consumer(['orders'])
    ->onError(function ($kafka, int $error, string $reason) {
        logger()->error("Kafka error: {$reason}");
    })
    ->onLog(function ($kafka, int $level, string $facility, string $message) {
        logger()->debug($message);
    })
    ->onStatistics(function ($kafka, string $json, int $length) {
        // Emitted every "statistics.interval.ms", when that option is set
    })
    ->onOffsetCommit(function ($kafka, int $error, array $partitions) {
        // Called with the result of every commit, including background and asynchronous ones
    });
```

The same methods are available on [connections](../advanced-usage/connections.md), where they apply to the producer and to every consumer of the connection. Each of them holds a single callback, so a consumer callback replaces the one of its connection. To receive these reports in several places, listen to the `StatisticsReported`, `KafkaErrorOccurred`, `PartitionsAssigned`, `PartitionsRevoked`, `OffsetsCommitted` and `OffsetCommitFailed` [events](../advanced-usage/events.md) instead. The `onRebalance` method sets the rebalance callback, see [partition discovery](partition-discovery.md) for simpler ways to react to partition assignments, and `onOAuthBearerTokenRefresh` is described in [SASL authentication](../advanced-usage/sasl-authentication.md).
