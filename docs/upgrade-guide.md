---
title: Upgrade guide
weight: 6
---

## Upgrade to v3.0 from v2.x

Version 3.0 has many breaking changes. The ones most likely to affect your application are:

- **Connections**: the configuration file now defines named connections. Publish the new configuration file and move your settings into it, see [connections](#connections).
- **Publishing**: `Kafka::publish()` receives the topic instead of the broker, is asynchronous, `withKafkaKey()` and `usingSerializer()` were renamed to `withKey()` and `withSerializer()`, and `withBodyKey()` was removed in favor of `withBody()`. See [publishing messages](#publishing-messages).
- **Failed messages**: without a dead letter queue, a failed message now stops the consumer instead of being skipped. Call `skipFailedMessages()` to keep the v2 behavior, see [failed messages](#failed-messages).
- **The `kafka:consume` command** now runs consumer classes, and consumers started without `--groupId` must keep the `anonymous` group, see [the kafka:consume command](#the-kafkaconsume-command).
- **Handlers**: the `Junges\Kafka\Contracts\MessageConsumer` argument of handlers was renamed to `Junges\Kafka\Contracts\Consumer`, see [consumer contracts and handlers](#consumer-contracts-and-handlers).
- **Queued handlers**: handlers implementing `ShouldQueue` are no longer dispatched to the queue, and run in the consumer without any error, see [queued handlers](#queued-handlers).

Changes that affect fewer applications:

- Several consumer builder methods were renamed, see [stopping consumers](#stopping-consumers), [configuration callbacks](#configuration-callbacks) and [consuming messages](#consuming-messages).
- Auto commit no longer commits every message synchronously, and custom committers only handle manual commits, see [committers](#committers).
- The `kafka:restart-consumers` command was renamed to `kafka:restart`, see [restarting consumers](#restarting-consumers).
- Middleware classes must declare a return type, see [middlewares](#middlewares).
- The headers describing the exception of dead letter queue messages were renamed, see [dead letter queue headers](#dead-letter-queue-headers).
- Faked consumers handle failed messages like real ones, see [testing](#testing).
- Three events were renamed, the `MessageSentToDlq` event has new properties, and consumer events receive the consumer, see [events](#events).

### Upgrading with an AI agent

The package ships a `laravel-kafka-v3-upgrade` skill, which guides AI agents through this upgrade. It finds the code affected by each change, asks you about the changes that alter runtime behavior, and migrates the configuration, the code and the deployment files. After requiring version 3.0, install it with [Laravel Boost](https://github.com/laravel/boost) by running `php artisan boost:install`, or `php artisan boost:update --discover` if Boost is already installed, in an interactive terminal, and select `mateusjunges/laravel-kafka` when it asks which third-party packages to install guidelines and skills from, as it is not selected by default. Without a terminal, for example when an agent runs the command, Boost asks nothing and does not install the skill. Without Boost, copy the `vendor/mateusjunges/laravel-kafka/resources/boost/skills/laravel-kafka-v3-upgrade` directory into the skills directory of your agent, for example `.claude/skills`. Then ask your agent to upgrade laravel-kafka to v3.

### Requirements

The minimum PHP version is now 8.3. Laravel 12 or newer and the `rdkafka` extension 6.x are still required. Update the package with:

```bash
composer require mateusjunges/laravel-kafka:^3.0 --with-all-dependencies
```

### Connections

The configuration file now defines named connections, each one pointing to a Kafka cluster. Publish the new configuration file and move your settings into the `default` connection:

```bash
php artisan vendor:publish --tag=laravel-kafka-config --force
```

| v2.x | v3.0 |
| --- | --- |
| `brokers` | `connections.default.brokers` |
| `securityProtocol` | `connections.default.security_protocol` |
| `sasl` | `connections.default.sasl`, where the `mechanisms` key was renamed to `mechanism`. The old key is still read. |
| `consumer_group_id` | `connections.default.consumer.group_id` |
| `consumer_timeout_ms` | `connections.default.consumer.timeout_ms` |
| `offset_reset` | `connections.default.consumer.options.auto.offset.reset` |
| `auto_commit` | `connections.default.consumer.auto_commit` |
| `compression` | `connections.default.producer.options.compression.codec` |
| `flush_timeout_in_ms` | `connections.default.producer.flush_timeout_ms` |
| `flush_retries` | `connections.default.producer.flush_retries` |
| `flush_retry_sleep_in_ms` | `connections.default.producer.flush_retry_sleep_ms` |
| `debug`, `partition`, `sleep_on_error` | Removed, they were not used. To enable librdkafka debug logging, set its `debug` option in `connections.default.options`, such as `'debug' => 'all'`. |
| `cache_driver` | `cache_store`, which defaults to the default cache store of your application. |

The default consumer group is now named after your application, the slug of `APP_NAME`, instead of `group`, so applications consuming from the same cluster don't share a group by accident. **If your consumers relied on the default group, set `KAFKA_CONSUMER_GROUP_ID=group` before upgrading**: a consumer in a new group has no committed offsets, so depending on `auto.offset.reset`, it would consume the topics again from the beginning, or skip the messages published while it was being deployed. This does not apply to consumers started by the `kafka:consume` command without `--groupId`: they used the `anonymous` group, whatever `KAFKA_CONSUMER_GROUP_ID` was set to, see [the kafka:consume command](#the-kafkaconsume-command).

Three environment variables were renamed. Rename them in your `.env` files and deployment configuration, as the old names are no longer read:

| v2.x | v3.0 |
| --- | --- |
| `KAFKA_MECHANISMS` | `KAFKA_MECHANISM` |
| `MESSAGE_ID_KEY` | `KAFKA_MESSAGE_ID_KEY` |
| `KAFKA_CACHE_DRIVER` | `KAFKA_CACHE_STORE` |

**If you set `MESSAGE_ID_KEY`, rename it before deploying**: otherwise, messages are published with their id in the default `laravel-kafka::message-id` header, and the applications consuming them no longer find it. The cache store no longer falls back to the `CACHE_DRIVER` and `CACHE_STORE` environment variables, it uses the default cache store of your application, which usually reads `CACHE_STORE`. Make sure it is the store you used before, and that it is shared by every server running consumers, or set `KAFKA_CACHE_STORE`.

The SASL configuration of the connection is now used by producers and by consumers created with `Kafka::consumer()`, not only by the `kafka:consume` command. The `security_protocol` is also used when it is not a SASL protocol, so you no longer need to set the `security.protocol` option to use `SSL`.

SASL credentials are now used whenever a username is set. With `security_protocol` set to `PLAINTEXT` or not set, `SASL_PLAINTEXT` is used, and with `SSL`, `SASL_SSL` is used. Previously, the credentials were silently ignored unless the security protocol was already a SASL one. The `securityProtocol` argument and the `getSecurityProtocol()` method of `Junges\Kafka\Config\Sasl` were removed, as the security protocol is part of the connection and consumer configuration.

See the [connections](/advanced-usage/connections) documentation for details.

### Publishing messages

`Kafka::publish()` and `Kafka::publishSync()` now accept the topic instead of the broker, and return a `Junges\Kafka\Producers\PendingMessage`. The brokers come from the connection, use `Kafka::connection('name')->publish()` to publish to another cluster.

```php
// v2.x
Kafka::publish('broker')->onTopic('orders')->withKafkaKey('key')->withBody($body)->send();

// v3.0
Kafka::publish('orders')->withKey('key')->withBody($body)->send();
```

`publish()` is now asynchronous. Every connection has a single producer, shared by every message published through it, and queued messages are flushed when the application terminates, after each queued job, before a consumer stores or commits the offset of a message, and when calling `Kafka::flush()`. Flush failures at these moments, and the messages Kafka did not deliver, are reported to your exception handler instead of thrown. Use `publishSync()` to flush each message as soon as it is sent.

The following methods were removed:

| Removed | Replacement |
| --- | --- |
| `Kafka::asyncPublish()`, `Kafka::publishAsync()` | `Kafka::publish()` |
| `Kafka::fresh()` | Not needed anymore. |
| `withKafkaKey()` | `withKey()` |
| `usingSerializer()` | `withSerializer()` |
| `withBodyKey()` on the producer builder and on `Junges\Kafka\Message\Message`, and `forgetBodyKey()` on `Message` | `withBody()`, with every key of the body: `->withBodyKey('id', 1)->withBodyKey('status', 'paid')` becomes `->withBody(['id' => 1, 'status' => 'paid'])`. |
| `withConfigOption()`, `withConfigOptions()`, `withTransactionalId()` | The `producer.options` key of the connection. |
| `withDebugEnabled()`, `withDebugDisabled()` | The librdkafka `debug` option, in the `producer.options` key of the connection, such as `'debug' => 'all'`. Use the `options` key to debug consumers too. |
| `withSasl()` on the producer | The `sasl` key of the connection. |
| `withFlushRetries()`, `withFlushTimeout()` | The `producer.flush_retries` and `producer.flush_timeout_ms` keys of the connection. |
| `withFlushCallback()` on the producer builder | Removed, as it reported every flushed message, including the ones that failed. Listen to the `MessageDeliveryFailed` event, or register a delivery report callback with `Kafka::connection()->onDeliveryReport()`. |
| `withErrorCb()`, `withLogCb()` and the other configuration callbacks on the producer builder | The renamed methods on the connection, such as `Kafka::connection()->onError()`. See the configuration callbacks section below. |
| `transactional()` | It had no effect. Use the producer of a connection with a `transactional.id`. |
| `build()` on the producer builder | `Kafka::connection()->producer()` |

The key, headers, body and topic set on a pending message are now applied on top of the message given to `withMessage()`, whether they are set before or after it. Previously, `withMessage()` discarded the changes made before it. The given message is no longer modified when it is sent.

The id of a `Junges\Kafka\Message\Message` is now generated once, when the message is created, instead of every time its headers were read. `getMessageIdentifier()` returns the same id for the whole life of the message, it matches the id sent to Kafka and the one in the `PublishingMessage` and `MessagePublished` events, and an id set in the message headers is no longer replaced. As the id is now part of the message headers, it is included in `toArray()`. `withHeaders()` keeps the id, unless the given headers contain one. The assertions of `Kafka::fake()` ignore the id when comparing messages.

`send()` now returns `void`. It used to return `true` even when the message was only queued.

The `Junges\Kafka\Producers\Builder` class and the `Junges\Kafka\Contracts\MessageProducer` contract were removed. The `Junges\Kafka\Contracts\Producer` contract methods changed: `produce()` returns `void` and accepts an optional serializer, and `flush()` returns `void`. The new `produceSync()` method delivers a message right away, and throws a `CouldNotPublishMessage` exception when Kafka does not acknowledge it. The new `hasFatalError()` method tells the connection when librdkafka can no longer use the producer, so it creates a new one. Custom implementations of the contract must add them. The delivery failures of messages published through a custom implementation are not reported, and are not detected by consumers whose handlers publish them. To keep them, extend the `Junges\Kafka\Producers\Producer` class instead.

Publishing through a connection with a `transactional.id` outside of `transaction()` now throws a `Junges\Kafka\Exceptions\Transactions\TransactionRequired` exception, which extends `LogicException`, instead of an `RdKafka\Exception` with the message "Local: Erroneous state". Faked connections throw it as well.

Initializing, committing and aborting transactions now wait for up to 30 seconds by default, instead of 1 second, which could time out on clusters with more latency. The timeout is set with the new `producer.transaction_timeout_ms` key of the connection, and the `$timeoutInMilliseconds` argument of the `beginTransaction()`, `commitTransaction()` and `abortTransaction()` methods of the producer contract now defaults to `null`, which uses that key. Custom implementations of the contract must update their signatures.

Transaction errors that are neither retriable, nor require an abort, nor fatal are now thrown as the original `RdKafka\KafkaErrorException`, instead of a `TransactionFatalErrorException`, as the producer can still be used.

### Consuming messages

`Kafka::consumer()` no longer accepts the brokers as its third argument. The consumer uses the brokers, SASL configuration, options and group id of the connection, use `Kafka::connection('name')->consumer()` to consume from another cluster, or `withBrokers()` to override the brokers of a single consumer.

`Junges\Kafka\Consumers\Builder::create()` now receives a `Junges\Kafka\Config\ConnectionConfig` instead of the brokers. You can get one from `Kafka::connection()->getConfig()`.

The order of the consumer builder methods no longer matters, as long as `build()` is called last:

- `withDlq()` without a topic name can be called before `subscribe()`. The dead letter queue is named when the consumer is built, after the first subscribed topic, or the topic of the first assigned partition. The `ConsumerException` thrown when there is no topic is now thrown by `build()`.
- `withPartitionAssignmentCallback()` was renamed to `onPartitionsAssigned()`, and `assignPartitionsWithOffsets()`, which sounded like a static assignment but receives a callback called on every rebalance, was renamed to `resolveOffsetsUsing()`. They no longer replace each other: when both are used, the partitions are assigned with the offsets returned by `resolveOffsetsUsing()`, and then passed to `onPartitionsAssigned()`. Combining them with `onRebalance()` now throws a `LogicException` when the consumer is built, instead of the last one silently replacing the others.

The consumer now retries only fetching messages when Kafka times out, not handling them. Previously, a timeout while handling a message, such as a commit that still timed out after the committer retries, made the consumer fetch the next message, skipping the one being handled. Now the exception is thrown by `consume()` and the consumer stops.

The consumer is now closed whenever `consume()` returns or throws, not only when it stops on a failure. Closing it commits the stored offsets, when auto commit is enabled, and leaves the consumer group right away, so its partitions are reassigned without waiting for the session to time out. As a consequence, `getAssignedPartitions()` returns an empty array once `consume()` returns.

### The kafka:consume command

The `kafka:consume` command now runs consumer classes, which extend `Junges\Kafka\KafkaConsumer`, instead of receiving the topics, the handler and the rest of the configuration as options. Its v2 options were removed, along with the `Junges\Kafka\Console\Commands\KafkaConsumer\Options` class. Move the configuration to a consumer class, which you can create with `php artisan make:kafka-consumer`:

```bash
# v2.x
php artisan kafka:consume --topics=orders --consumer="App\Handlers\OrderHandler" --groupId=orders --dlq=orders-dlq --maxTime=3600

# v3.0
php artisan kafka:consume OrdersConsumer --max-time=3600
```

```php
namespace App\Kafka\Consumers;

use Junges\Kafka\Contracts\Consumer;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\KafkaConsumer;

class OrdersConsumer extends KafkaConsumer
{
    public function topics(): array
    {
        return ['orders'];
    }

    public function group(): ?string
    {
        return 'orders';
    }

    public function dlq(): ?string
    {
        return 'orders-dlq';
    }

    public function handle(ConsumerMessage $message, Consumer $consumer): void
    {
        // The code of the v2 handler class.
    }
}
```

Each v2 option moves to the consumer class, to the connection, or to a renamed option of the command:

| v2.x | v3.0 |
| --- | --- |
| `--topics` | The `topics()` method. |
| `--consumer` | The `handle()` method, with the code of the handler class. |
| `--groupId` | The `group()` method. |
| `--dlq` | The `dlq()` method. |
| `--deserializer` | The `consumer.deserializer` key of the connection, or `$builder->withDeserializer()` in the `configure()` method. |
| `--securityProtocol` | The `security_protocol` key of the connection. |
| `--commit` | Removed, see [committers](#committers). |
| `--maxMessage` | Remove it. v2 ignored it, so its consumers never stopped after a number of messages. The `--max-messages` option does stop the consumer, so only use it when your process monitor restarts consumers that exit successfully. |
| `--maxTime` | The `--max-time` option. Remove it when it was `0`, which meant no limit in v2 and is now rejected. |

**If you ran `kafka:consume` without `--groupId`, return `'anonymous'` from `group()`.** In v2, the command used the `anonymous` group when `--groupId` was not given, ignoring `KAFKA_CONSUMER_GROUP_ID`. A consumer class without `group()` uses the group of the connection instead, which has no committed offsets, so depending on `auto.offset.reset`, it would consume the topics again from the beginning, or skip the messages published while it was being deployed.

The v2 command also always enabled auto commit, ignoring `KAFKA_AUTO_COMMIT`. If you set it to `false`, call `$builder->withAutoCommit()` in the `configure()` method of the consumer classes replacing these commands.

The new `--stop-when-empty` option stops the consumer once there are no messages left. The command now writes a line for each message, like `queue:work`, and exits with a failure status code when consuming fails, instead of throwing the exception. See [consumer classes](/consuming-messages/class-structure) for details.

### Restarting consumers

The `kafka:restart-consumers` command was renamed to `kafka:restart`, like `queue:restart`. Update your deployment scripts:

```bash
# v2.x
php artisan kafka:restart-consumers

# v3.0
php artisan kafka:restart
```

It now accepts the names of the consumers to restart, or the names of their classes. Every consumer is restarted when none is given, as before.

When you deploy v3, restart the consumers still running v2 with `php artisan kafka:restart`, without arguments, since v2 consumers only listen to the signal sent to every consumer. The signal only reaches them when v3 uses the same cache store as v2, see the cache store note in [connections](#connections).

### Consumer contracts and handlers

The names of the consumer types were cleaned up:

- `Junges\Kafka\Contracts\MessageConsumer`, the consumer passed to handlers, middlewares and callbacks, was renamed to `Junges\Kafka\Contracts\Consumer`. Update the type of the `$consumer` argument of your handlers.
- The abstract `Junges\Kafka\Contracts\Consumer` class, previously used as the base of handler classes, was removed. Handler classes implement the `Junges\Kafka\Contracts\Handler` interface instead, or extend `Junges\Kafka\KafkaConsumer`. Its `failed()` method was replaced by the `failed()` method of consumer classes and the `onMessageFailed()` method of the consumer builder, which are notified of failed messages. Its `producerKey()` method was removed, messages sent to the dead letter queue keep their key.
- The `Junges\Kafka\Contracts\ConsumerBuilder` and `Junges\Kafka\Contracts\InteractsWithConfigCallbacks` contracts were removed, as nothing depended on them. Type hint the `Junges\Kafka\Consumers\Builder` class instead.
- `Junges\Kafka\Consumers\CallableConsumer` was renamed to `Junges\Kafka\Consumers\MessageHandler`, and the `consumer` argument of `Junges\Kafka\Config\Config` was renamed to `handler`, with its `getConsumer()` method renamed to `getHandler()`.

```diff
-use Junges\Kafka\Contracts\MessageConsumer;
+use Junges\Kafka\Contracts\Consumer;

-function (ConsumerMessage $message, MessageConsumer $consumer) {
+function (ConsumerMessage $message, Consumer $consumer) {
```

### Queued handlers

Handlers implementing `Illuminate\Contracts\Queue\ShouldQueue` are no longer dispatched to the queue, along with the `Junges\Kafka\Consumers\DispatchQueuedHandler` job. **They now run in the consumer process without any error**, as nothing checks for the interface anymore, so search your handlers for `ShouldQueue`. To keep handling the messages on the queue, dispatch your own job from the handler, with the data it needs:

```php
// v2.x
class OrderHandler implements Handler, ShouldQueue
{
    public function __invoke(ConsumerMessage $message, ?MessageConsumer $consumer = null): void
    {
        // Process the order...
    }

    public function onConnection(): string
    {
        return 'redis';
    }

    public function onQueue(): string
    {
        return 'orders';
    }
}

// v3.0
class OrderHandler implements Handler
{
    public function __invoke(ConsumerMessage $message, Consumer $consumer): void
    {
        ProcessOrder::dispatch($message->getBody())->onConnection('redis')->onQueue('orders');
    }
}
```

Carry over the connection and queue of the handler. v2 sent the handlers without an `onQueue()` method to the queue named `default`, which may not be the default queue of the connection.

As in v2, the offset of the message is stored once the job is dispatched, not once it is processed, so a job that fails is handled by the queue, not by the consumer. The consumer middlewares now run before the job is dispatched, instead of inside it.

### Middlewares

The `__invoke` method of the `Junges\Kafka\Contracts\Middleware` interface now declares a `mixed` return type. Add it to your middleware classes:

```diff
-public function __invoke(ConsumerMessage $message, callable $next)
+public function __invoke(ConsumerMessage $message, callable $next): mixed
```

Middleware classes given by name, such as `withMiddleware(LogMessages::class)`, are now resolved from the service container instead of being created with `new`, so their constructor can receive dependencies. They are resolved once per consumer, instead of once per message, so the same instance handles every message. Middlewares can also be registered for every consumer with `Kafka::consumerMiddleware()`, see [middlewares](/advanced-usage/middlewares).

### Stopping consumers

The consumer builder methods that stop the consumer were renamed, to read as a family and to make the units explicit. They match the options of the `kafka:consume` command:

| v2.x | v3.0 |
| --- | --- |
| `withMaxMessages()` | `stopAfterMessages()` |
| `withMaxTime()` | `stopAfterSeconds()` |
| `stopAfterLastMessage()` | `stopWhenEmpty()` |

### Consumer builder

The `withConsumerGroupId()` method of the consumer builder was renamed to `withGroupId()`, and it no longer accepts `null`. The group of the connection is used when it is not called.

The `usingDeserializer()` and `usingCommitterFactory()` methods were renamed to `withDeserializer()` and `withCommitterFactory()`, like the other methods that set a value on the builder. The `withManualCommit()` method was removed, use `withAutoCommit(false)` instead. `withMiddleware()` now also accepts a list of middlewares, like `Kafka::consumerMiddleware()`, so an array is always a list: give a method of an object as `$object->method(...)` instead of `[$object, 'method']`. Both methods check their middlewares when they are registered, and `consumerMiddleware()` of the `Junges\Kafka\Contracts\Manager` contract now accepts any callable instead of only closures.

The `$mechanisms` parameter of `withSasl()` was renamed to `$mechanism`, as it receives a single mechanism, which affects calls using named arguments. `withSasl()` now also accepts the new `Junges\Kafka\Config\SaslMechanism` and `Junges\Kafka\Config\SecurityProtocol` enums, and when no security protocol is given, it keeps the encryption of the connection: `SASL_SSL` is used when the connection uses `SSL` or `SASL_SSL`, and `SASL_PLAINTEXT` otherwise. Previously, `SASL_PLAINTEXT` was always used.

The `withSecurityProtocol()` method of the consumer builder was removed, as a consumer uses the security protocol of its connection, or the one given to `withSasl()`. To use another security protocol for a single consumer, set the `security.protocol` option with `withOption()`. The `mechanisms` argument of the `Junges\Kafka\Config\Sasl` constructor and its `getMechanisms()` method were renamed to `mechanism` and `getMechanism()`.

### Configuration callbacks

The methods setting librdkafka configuration callbacks were renamed, on both the consumer builder and connections:

| v2.x | v3.0 |
| --- | --- |
| `withErrorCb()` | `onError()` |
| `withLogCb()` | `onLog()` |
| `withStatsCb()` | `onStatistics()` |
| `withRebalanceCb()` | `onRebalance()` |
| `withOffsetCommitCb()` | `onOffsetCommit()` |
| `withOAuthBearerTokenRefreshCallback()` | `onOAuthBearerTokenRefresh()` |
| `withDrMsgCb()` | `onDeliveryReport()`, only on connections, as delivery reports are only sent to producers. |
| `withConsumeCb()` | Removed. librdkafka only calls it from its poll based consume API, which the consumer does not use, so it was never called. |

### Failed messages

Failed messages are now safe by default. Without a dead letter queue, the consumer stops when a message fails, after its retries are used, and `consume()` throws a `Junges\Kafka\Exceptions\ConsumerException`. The offset of the failed message is not committed, so it is consumed again once the consumer is restarted. In v2, the consumer committed the offset of the failed message and moved on, losing it.

This is what `stopOnFailure()` did in v2.12 and v2.13, so that method was removed. Remove it from your consumers. To keep the v2 behavior, call the new `skipFailedMessages()` method. A `Junges\Kafka\Events\MessageSkipped` event is dispatched for every skipped message.

```php
// v2.x: skipping failed messages was the default
Kafka::consumer(['page-views'])->withHandler($handler);

// v3.0
Kafka::consumer(['page-views'])->skipFailedMessages()->withHandler($handler);
```

A closure given to `stopOnFailure()` in v2.13 becomes a closure given to `skipFailedMessages()`, with the condition negated, as it now tells which failed messages are skipped instead of which ones stop the consumer:

```php
// v2.13
Kafka::consumer(['orders'])->stopOnFailure(fn (Throwable $e) => $e instanceof QueryException);

// v3.0
Kafka::consumer(['orders'])->skipFailedMessages(fn (Throwable $e) => ! $e instanceof QueryException);
```

The `kafka:consume` command follows the new default as well.

With auto commit enabled, every consumer now sets the `enable.auto.offset.store` option to `false` and stores the offset of each message only after it is processed or skipped, even when set to `true` through `withOptions()`. In v2, this only happened when `stopOnFailure()` or `retryFailedMessages()` were used.

Delivering the messages a handler publishes is now part of handling a message. When Kafka does not deliver one of them, the consumed message fails like when the handler throws, with a `Junges\Kafka\Exceptions\CouldNotPublishMessage` exception, so it is retried, sent to the dead letter queue, skipped or stops the consumer. In v2, the consumed message was committed even though the messages its handler published were lost. Calling `commit()` or `commitAsync()` from a handler also throws that exception when a message the handler published can't be delivered.

See [handling failed messages](/consuming-messages/handling-failed-messages) for details.

The `getHeaders()` method of the `Junges\Kafka\Contracts\KafkaMessage` contract now returns `array` instead of `?array`, as headers are never null, and `getBody()` declares a `mixed` return type. Custom implementations of the message contracts must update their signatures.

The `Junges\Kafka\Contracts\ConsumerMessage` contract has new `getAttempts()` and `withAttempts()` methods, which expose how many times the handler was called with a message when failed messages are retried, and a new `withHeaders()` method, which returns a copy of the message with the given headers. Custom implementations of the contract must add them. Custom deserializers that return a new message should create it with the attempts of the original message, or leave the default of `1`, as the consumer sets the attempt number after deserializing.

Failed messages are now published to the dead letter queue by the package producer, using the producer options and flush settings of the connection, except `transactional.id`. They are flushed right away, and if the dead letter queue can't be reached, `consume()` throws a `Junges\Kafka\Exceptions\CouldNotPublishMessage` exception without storing the offset of the message, so it is consumed again. Previously, the flush result was ignored, and the offset was stored even when the message never reached the dead letter queue. As they are published by the package producer, dead letter queue messages also dispatch the `PublishingMessage` and `MessagePublished` events.

### Dead letter queue headers

The headers describing the exception of the messages sent to the dead letter queue were renamed, to use the same `laravel-kafka::` prefix as the message id header. If something reads them, such as a consumer of the dead letter queue, update it:

| v2.x | v3.0 |
| --- | --- |
| `kafka_throwable_message` | `laravel-kafka::exception-message`, now cut to its first 4 KB. |
| `kafka_throwable_code` | `laravel-kafka::exception-code` |
| `kafka_throwable_class_name` | `laravel-kafka::exception-class` |

Dead letters now also carry the topic, partition, offset and timestamp of the original message, the consumer group, the number of attempts and the time the message failed. Their names are available as constants of `Junges\Kafka\Consumers\DeadLetterHeaders`, see [configuring a dead letter queue](/consuming-messages/configuring-consumer-options#configuring-a-dead-letter-queue). The context of `ContextAware` exceptions can no longer overwrite these headers.

Messages already in the dead letter queue keep the old headers, so a consumer of the dead letter queue should read both names until they are processed.

### Committers

In auto commit mode, the consumer no longer commits the offset of each message synchronously. Offsets are stored after each message is processed, and librdkafka commits them in the background every `auto.commit.interval.ms`, 5 seconds by default, and when the consumer stops. In our measurements against a local broker, this made consuming more than ten times faster. If the consumer process crashes, the messages processed since the last background commit are consumed again, while in v2 at most the last batch was. Lower the `auto.commit.interval.ms` option to make that window shorter. Background commit failures are reported to the offset commit callback, set with `onOffsetCommit()`.

As a consequence, the following were removed:

- The `commitMessage()` and `commitDlq()` methods of the `Junges\Kafka\Contracts\Committer` contract, which now only handles the commits made by handlers through `commit()` and `commitAsync()`. To monitor failed messages, listen to the `Junges\Kafka\Events\MessageFailed` event, see [events](#events).
- The `withCommitBatchSize()` and `withMaxCommitRetries()` consumer builder methods, and the `--commit` option of the `kafka:consume` command.
- The `Junges\Kafka\Commit\BatchCommitter` and `Junges\Kafka\Commit\RetryableCommitter` classes. `DefaultCommitterFactory` no longer receives a `MessageCounter`.
- The `commit` and `maxCommitRetries` arguments of `Junges\Kafka\Config\Config`, with their `getCommit()` and `getMaxCommitRetries()` methods.

The `commit()` and `commitAsync()` methods of the `Junges\Kafka\Contracts\Consumer` and `Junges\Kafka\Contracts\Committer` contracts now declare the values they accept, `ConsumerMessage|Message|array|null`, instead of `mixed`, and the parameter of `Consumer::commitAsync()` was renamed from `$message_or_offsets` to `$messageOrOffsets`, like the other ones. Custom committers must update their signatures.

Errors committing offsets with `commit()` and `commitAsync()` are no longer logged with the `COMMIT_ERROR` prefix. In v2, only the errors committing an `RdKafka\Message` could be logged. Now, the consumer only throws the original exception. When the handler does not catch it, the message fails, so the exception is reported like any other handler failure, see [handling failed messages](/consuming-messages/handling-failed-messages). A handler that catches it decides what to log. To monitor the commits that Kafka rejects, listen to the `Junges\Kafka\Events\OffsetCommitFailed` event, see [events](#events).

The `Junges\Kafka\Commit\SeekToCurrentErrorCommitter` class, deprecated in v2.12.0, was removed. It did not make failed messages be consumed again. Use `retryFailedMessages()` or a dead letter queue instead, see [handling failed messages](/consuming-messages/handling-failed-messages).

### Removed classes and methods

The following classes and methods were removed, as they were no longer used or were superseded:

- `Junges\Kafka\Handlers\RetryableHandler`, `Junges\Kafka\Handlers\RetryStrategies\DefaultRetryStrategy` and the `Junges\Kafka\Contracts\RetryStrategy` contract. Use `retryFailedMessages()` on the consumer builder, or the `tries()` and `backoff()` methods of consumer classes, see [handling failed messages](/consuming-messages/handling-failed-messages).
- `Junges\Kafka\Retryable`, the `Junges\Kafka\Contracts\Sleeper` contract and `Junges\Kafka\Commit\NativeSleeper`.
- `CouldNotPublishMessage::getKafkaErrorCode()` and `CouldNotPublishMessage::flushError()`. The librdkafka error code is available through `getCode()`.
- `AbstractMessage::setTopicName()`. Use `onTopic()` on messages you publish.
- `Junges\Kafka\Logger` and the `Junges\Kafka\Contracts\Logger` contract. Consumers no longer write their errors to the standard output as JSON, with the payload of the message. Failed messages are only reported through the Laravel exception handler, with the topic, partition and offset of the message in the log context. Errors received from Kafka are thrown, and retries dispatch the `RetryingMessage` event. Remove the bindings of custom loggers. To log or redact failures yourself, use the exception handler or listen to the `MessageFailed` and `RetryingMessage` events.

### Events

Three events were renamed, so their names follow the same conventions as the other events and methods of the package:

| v2.x | v3.0 |
| --- | --- |
| `Junges\Kafka\Events\MessageSentToDLQ` | `Junges\Kafka\Events\MessageSentToDlq`, like the `withDlq()` method. |
| `Junges\Kafka\Events\StartedConsumingMessage` | `Junges\Kafka\Events\ConsumingMessage`, like `PublishingMessage`. |
| `Junges\Kafka\Events\CouldNotPublishMessage` | `Junges\Kafka\Events\PublishingFailed`, so it no longer shares its name with the `Junges\Kafka\Exceptions\CouldNotPublishMessage` exception, which keeps its name. |

Replace every use of `MessageSentToDLQ`, even though PHP class names ignore case: listeners registered for `MessageSentToDLQ` raise no error, but they are never called, as Laravel matches listeners by the exact class name. On case sensitive filesystems, the old name also fails to autoload.

The `Junges\Kafka\Events\MessageSentToDlq` event now describes both the consumed message and the one published to the dead letter queue:

- Its new `message` property holds the consumed `ConsumerMessage`, with its topic, partition and offset, its new `topic` property holds the dead letter queue topic, and its new `consumer` property holds the consumer.
- Its `headers` property now holds the headers published to the dead letter queue, which include the [headers describing the failure](#dead-letter-queue-headers), instead of the headers of the consumed message. Those are available through `$event->message->getHeaders()`.
- Its `messageIdentifier` property was removed. Use the `getMessageIdentifier()` method, which now always returns a string.
- Its `throwable` property is no longer nullable.

The `ConsumingMessage`, `MessageConsumed` and `MessageSkipped` events have a new `consumer` property, the `Junges\Kafka\Contracts\Consumer` that dispatched them, which their constructor requires. This only affects code creating these events, such as tests dispatching them.

Many events were added, among them `MessageFailed`, dispatched for every failed message whatever happens to it next, `RetryingMessage`, `ConsumerStarting` and `ConsumerStopped`, `PartitionsAssigned` and `PartitionsRevoked`, and `MessageDelivered`. See [events](/advanced-usage/events).

To dispatch the rebalance, offset commit and statistics events, consumers now always set their own rebalance, offset commit and statistics callbacks, which call the ones registered with `onRebalance()`, `onOffsetCommit()` and `onStatistics()`. Without a rebalance callback, the consumer assigns the partitions itself, the way librdkafka does.

### Manager

The `Junges\Kafka\Factory` is now a singleton, also bound to the `Junges\Kafka\Contracts\Manager` contract. The contract no longer contains the `fresh()`, `shouldFake()` and `shouldReceiveMessages()` methods, and has new `connection()`, `publishSync()`, `consumerFor()`, `consumerMiddleware()`, `configureConsumersUsing()`, `transaction()`, `lag()`, `flush()` and `getDefaultConnection()` methods.

The `Junges\Kafka\Contracts\Consumer` contract has new `pause()`, `resume()`, `getName()`, `getConnectionName()`, `getGroupId()` and `getTopics()` methods. Custom implementations of the contract must add them. The second argument of the `Junges\Kafka\Connection` constructor, which only matters when extending it, is now a closure configuring the builder of each consumer, instead of a closure returning the global middlewares.

`stopAfterMessages()` and `stopAfterSeconds()` now throw an `InvalidArgumentException` for a number below 1. A message limit below 1 used to make the consumer run forever, and a time limit of `0` meant no limit. The `--max-messages` and `--max-time` options of `kafka:consume` now fail unless they are a whole number of at least 1, where `0` used to be ignored. The message limit and `consumedMessagesCount()` are counted again on each call to `consume()`, instead of from when the consumer was built. The `maxMessages` and `maxTime` arguments of `Junges\Kafka\Config\Config`, and the return values of its `getMaxMessages()` and `getMaxTime()` methods, are now `null` instead of `-1` and `0` when there is no limit, and the constructor rejects values below 1.

### Testing

Faked consumers now handle failed messages like real ones: they retry them, call the failure callback, and send them to the dead letter queue, skip them, or stop. Messages sent to the dead letter queue are recorded as published, so `Kafka::assertPublishedOn()` sees them, and a test asserting that nothing was published with `assertNothingPublished()` fails when a message is sent to the dead letter queue. A test with a failing handler and no dead letter queue now gets a `Junges\Kafka\Exceptions\ConsumerException`, with the exception thrown by the handler available through `getPrevious()`, instead of that exception itself. Faked consumers also dispatch the `ConsumingMessage` and `MessageConsumed` events, and run the `beforeConsuming()` and `afterConsuming()` callbacks. Like real consumers, they give a message without an id a new one, so `getMessageIdentifier()` no longer throws `MessageIdNotSet` in handlers. A test comparing the handled message with the one given to `shouldReceiveMessages()` must ignore that header.

The assertions of `Kafka::fake()` now accept a callback in place of the expected message, as in `Kafka::assertPublishedOn('orders', fn ($message) => ...)`, and their `$expectedMessage` parameter was renamed to `$expected`, which affects calls using named arguments. When both an expected message and a callback are given, a published message must now match both: previously, the expected message was ignored when a callback was given. The new `assertNotPublished()` and `assertNothingPublishedOn()` assertions were added, and all the constructor arguments of `ConsumedMessage` except the topic and the body now have defaults.

`Kafka::fake()` now replaces the manager with a `Junges\Kafka\Support\Testing\Fakes\KafkaFake`, which extends the `Factory`, so every connection publishes to the fake. The `ProducerBuilderFake` class was removed, and `KafkaFake` no longer receives the manager in its constructor.

## Upgrade to v2.11 from v2.10

- **BREAKING CHANGE**: Dropped support for Laravel 10 and Laravel 11. The minimum supported Laravel version is now 12.0

## Upgrade to v2.10 from v2.9

No breaking changes. Notable additions:

- **ContextAware exceptions**: Exceptions implementing `Junges\Kafka\Contracts\ContextAware` will now have their context forwarded as headers when messages are sent to the DLQ. See the [configuring consumer options](/consuming-messages/configuring-consumer-options) docs for details.
- **Async producer flush callback**: You can now pass a callback via `withFlushCallback()` on the producer builder to be notified when async messages are flushed.
- **Removed `@internal` annotations** from public interfaces and traits, making them safe to implement/use in userland code.

## Upgrade to v2.9 from v2.8

- **BREAKING CHANGE**: Deprecated producer batch messages feature has been removed (`MessageBatch`, `sendBatch`, `produceBatch`). Use `Kafka::asyncPublish()` instead for better performance
- **BREAKING CHANGE**: Deprecated consumer batch messages feature has been removed (`enableBatching()`, `withBatchSizeLimit()`, `withBatchReleaseInterval()`). Process messages individually in your consumer handler
- Removed classes: `BatchMessageConsumer`, `HandlesBatchConfiguration`, `BatchConfig`, `NullBatchConfig`, `CallableBatchConsumer`, etc.
- Removed events: `BatchMessagePublished`, `MessageBatchPublished`, `PublishingMessageBatch`

## Upgrade to v2.8 from v2.x
The only breaking change in this version was the change in the `Junges\Kafka\Contracts\Handler` contract signature.

The `handle` method now requires a second parameter of type `Junges\Kafka\Contracts\MessageConsumer`.

Here's the updated signature:
```diff
class MyHandler implements Handler {
-    public function __invoke(ConsumerMessage $message): void {
+    public function __invoke(ConsumerMessage $message, MessageConsumer $consumer): void {
        // Process message here...
    }
}
```

If you are handling your messages using a closure, no changes are needed as the closure signature already supports the second parameter.

## Upgrade to v2.x from v1.13.x

## High impact changes
 - The `\Junges\Kafka\Contracts\CanProduceMessages` contract was renamed to `\Junges\Kafka\Contracts\MessageProducer`
- The `\Junges\Kafka\Contracts\KafkaProducerMessage` contract was renamed to `\Junges\Kafka\Contracts\ProducerMessage`
- The `\Junges\Kafka\Contracts\CanConsumeMessages` was renamed to `\Junges\Kafka\Contracts\MessageConsumer`
- The `\Junges\Kafka\Contracts\KafkaConsumerMessage` was renamed to `\Junges\Kafka\Contracts\ConsumerMessage`
- The `\Junges\Kafka\Contracts\CanPublishMessagesToKafka` contract was removed.
- The `\Junges\Kafka\Contracts\CanConsumeMessagesFromKafka` was removed.
- The `\Junges\Kafka\Contracts\CanConsumeBatchMessages` contract was renamed to `\Junges\Kafka\Contracts\BatchMessageConsumer`
- The `\Junges\Kafka\Contracts\CanConsumeMessages` contract was renamed to `\Junges\Kafka\Contracts\MessageConsumer`
- Introduced a new `\Junges\Kafka\Contracts\Manager` used by `\Junges\Kafka\Factory` class

### The `withSasl` method signature was changed.

The `withSasl` method now accepts all `SASL` parameters instead of a `Sasl` object.
```php
public function withSasl(string $username, string $password, string $mechanisms, string $securityProtocol = 'SASL_PLAINTEXT');
```

### Handler functions require a second parameter

In v2 handler functions and handler classes require a `\Junges\Kafka\Contracts\MessageConsumer` as a second argument.

```diff
$consumer = Kafka::consumer(['topic'])
    ->withConsumerGroupId('group')
-    ->withHandler(function(ConsumerMessage $message) {
+    ->withHandler(function(ConsumerMessage $message, MessageConsumer $consumer) {
        //
    })
```

### Renamed `createConsumer` method
The `Kafka::createConsumer` method has been renamed to just `consumer`

### Renamed `publishOn` method
The `Kafka::publishOn` method has been renamed to `publish`, and it does not accept the `$topics` parameter anymore.

Please chain a call to `onTopic` to specify in which topic the message should be published.

```php
\Junges\Kafka\Facades\Kafka::publish('broker')->onTopic('topic-name');
```

### Setting `onStopConsuming` callbacks

To set `onStopConsuming` callbacks you need to define them while building the consumer, instead of after calling the `build` method as in `v1.13.x`:

```diff
$consumer = Kafka::consumer(['topic'])
    ->withConsumerGroupId('group')
    ->withHandler(new Handler)
+    ->onStopConsuming(static function () {
+        // Do something when the consumer stop consuming messages
+    })
    ->build()
-    ->onStopConsuming(static function () {
-        // Do something when the consumer stop consuming messages
-    })
```


### Updating dependencies
**PHP 8.2 Required**

This package now requires PHP 8.2 or higher.

You can use tools such as [rector](https://github.com/rectorphp/rector) to upgrade your app to PHP 8.2.
