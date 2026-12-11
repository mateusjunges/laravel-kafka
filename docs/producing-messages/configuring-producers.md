---
title: Configuring your kafka producer
weight: 2
---

Each connection has a single producer, shared by every message published through that connection. The producer is configured in the connection configuration, in your `config/kafka.php` file.

```+parse
<x-sponsors.request-sponsor/>
```

### Defining configuration options

The `producer.options` key of a connection accepts any librdkafka option. You can check all available options [here][rdkafka_config]. Options defined in the `options` key of the connection are applied to both producers and consumers.

```php
'connections' => [
    'default' => [
        'brokers' => env('KAFKA_BROKERS', 'localhost:9092'),

        'options' => [
            'client.id' => 'my-application',
        ],

        'producer' => [
            'options' => [
                'compression.codec' => 'snappy',
                'enable.idempotence' => true,
                'linger.ms' => 5,
            ],
        ],
    ],
],
```

To enable debug mode while developing your application, set the `debug` option:

```php
'options' => [
    'debug' => 'all',
],
```

### Flushing

The `flush_timeout_ms`, `flush_retries` and `flush_retry_sleep_ms` keys of the `producer` configuration define how long to wait for queued messages to be delivered when flushing the producer, and how many times to retry before giving up.

Messages that could not be delivered are reported to your exception handler, and dispatched as `MessageDeliveryFailed` [events](../advanced-usage/events.md), see [asynchronous publishing](producing-messages.md#asynchronous-publishing). To be notified of the delivery of every message, register a delivery report callback on the connection with `onDeliveryReport()`.

### Configuration callbacks

librdkafka configuration callbacks, such as the error, log and OAUTHBEARER token refresh callbacks, are registered on the connection. Because the producer is created the first time a message is published, register them before publishing any message, for example in the `boot` method of a service provider:

```php
use Junges\Kafka\Facades\Kafka;

Kafka::connection()
    ->onError(function ($kafka, int $err, string $reason) {
        logger()->error($reason);
    })
    ->onLog(function ($kafka, int $level, string $facility, string $message) {
        logger()->debug($message);
    });
```

Delivery failures are also dispatched as `Junges\Kafka\Events\MessageDeliveryFailed` events, so you usually don't need a delivery report callback, registered with `onDeliveryReport()`, to find out about them.

Callbacks registered on a connection are applied to its producer and to the consumers created using it. Registering a callback after the connection's producer was created throws a `LogicException`, because librdkafka can't change the configuration of an existing producer.

### Transactions

Transactions deliver a group of messages all together, or not at all. To use them, set a `transactional.id` in the producer options of a dedicated connection. Every message published through that connection must then be published inside a transaction:

```php
'connections' => [
    'payments' => [
        'brokers' => env('KAFKA_BROKERS'),
        'producer' => [
            'options' => [
                'transactional.id' => 'payments-'.gethostname().'-'.getmypid(),
            ],
        ],
    ],
],
```

Then, publish the messages inside the `transaction` method of the connection:

```php
use Junges\Kafka\Connection;
use Junges\Kafka\Facades\Kafka;

Kafka::connection('payments')->transaction(function (Connection $connection) {
    $connection->publish('ledger')->withBody(['order_id' => 1, 'amount' => 100])->send();
    $connection->publish('invoices')->withBody(['order_id' => 1])->send();
});
```

When the transactional connection is the default one, `Kafka::transaction()` runs the transaction on it, like `DB::transaction()` does for databases:

```php
Kafka::transaction(function (Connection $connection) {
    $connection->publish('ledger')->withBody(['order_id' => 1, 'amount' => 100])->send();
});
```

The transaction is committed once the callback returns, and the value returned by the callback is returned by `transaction`. If the callback throws, the transaction is aborted, none of its messages are delivered, and the exception is rethrown.

Kafka only accepts messages from a producer with a `transactional.id` inside a transaction, so publishing through such a connection outside the callback of `transaction` throws a `Junges\Kafka\Exceptions\Transactions\TransactionRequired` exception, which extends `LogicException`. Faked connections behave the same way. Use a separate connection without a `transactional.id` for the messages you publish outside transactions. A `transactional.id` that is `null` or empty, for instance from an environment variable that is not set, leaves the connection without transactions.

Kafka reports some transaction errors as temporary. When starting or committing a transaction fails with a retriable error, for instance while the transaction coordinator of a new cluster is loading, it is retried, and when Kafka requires the transaction to be aborted, it is aborted and the callback runs again. Both happen up to 3 times, which you can change with the `attempts` argument:

```php
Kafka::connection('payments')->transaction($callback, attempts: 5);
```

Initializing transactions, which happens before the first one, and committing or aborting a transaction wait for the transaction coordinator of the cluster, and for a commit, for its messages to be delivered. Each of these calls waits for up to 30 seconds by default, and a timeout is retried like the other retriable errors, so a transaction can block for several times that long on an unreachable cluster. Keep this in mind for web requests and queued jobs with their own timeouts. You can change how long to wait with the `transaction_timeout_ms` key of the `producer` configuration of the connection:

```php
'payments' => [
    'brokers' => env('KAFKA_BROKERS'),
    'producer' => [
        'transaction_timeout_ms' => 60000,
        'options' => ['transactional.id' => 'payments-'.gethostname().'-'.getmypid()],
    ],
],
```

When a commit times out on every attempt, `transaction` throws a `TransactionShouldBeRetriedException`, but the commit may still succeed in the background, so retrying the whole transaction could publish its messages twice. The connection then replaces its producer, and Kafka completes or aborts the pending transaction once the new producer starts its first transaction.

As the callback may run more than once, avoid side effects in it other than publishing messages. Kafka allows a single producer at a time for each `transactional.id`: when a producer starts a transaction, older producers using the same id are fenced off and their transactions fail. Every process publishing transactions, such as each PHP-FPM worker or queue worker, must therefore use its own id, which is why the example includes the host name and the process id.

Some errors are fatal, such as a producer being fenced off: `transaction` throws them without aborting the transaction, usually as a `Junges\Kafka\Exceptions\Transactions\TransactionFatalErrorException`, as the producer can't be used anymore. The connection then discards that producer, so the next message or transaction on it uses a new one. Transactions can't be nested: calling `transaction` from the callback of another transaction on the same connection throws a `LogicException`.

[rdkafka_config]:https://github.com/confluentinc/librdkafka/blob/master/CONFIGURATION.md
