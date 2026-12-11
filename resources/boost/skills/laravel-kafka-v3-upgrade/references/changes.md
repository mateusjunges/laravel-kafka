# laravel-kafka v2 to v3 changes

Each section lists what to search for, and how to change it. The full upgrade guide is in `vendor/mateusjunges/laravel-kafka/docs/upgrade-guide.md`, and at https://laravelkafka.com.

## Configuration (`config/kafka.php`)

The file now defines named connections. Move each value the application customized into the `default` connection. The v2 defaults are between parentheses, and the environment variables read by each key did not change, except the ones listed after the table:

| v2 key (v2 default) | v3 key |
| --- | --- |
| `brokers` (`localhost:9092`) | `connections.default.brokers` |
| `securityProtocol` (`PLAINTEXT`) | `connections.default.security_protocol` |
| `sasl.mechanisms` (`PLAINTEXT`), `sasl.username` (`null`), `sasl.password` (`null`) | `connections.default.sasl.mechanism`, `.username`, `.password`. The default mechanism is `PLAIN` instead of `PLAINTEXT`, which is not a SASL mechanism. |
| `consumer_group_id` (`group`) | `connections.default.consumer.group_id` |
| `consumer_timeout_ms` (`2000`) | `connections.default.consumer.timeout_ms` |
| `offset_reset` (`latest`) | `connections.default.consumer.options` with the `auto.offset.reset` option |
| `auto_commit` (`true`) | `connections.default.consumer.auto_commit`. When `false`, consumers commit manually, like `withAutoCommit(false)`: the handler must call `$consumer->commit($message)`. |
| `compression` (`snappy`) | `connections.default.producer.options` with the `compression.codec` option |
| `flush_timeout_in_ms` (`1000`), `flush_retries` (`10`), `flush_retry_sleep_in_ms` (`100`) | `connections.default.producer.flush_timeout_ms`, `.flush_retries`, `.flush_retry_sleep_ms` |
| `debug`, `partition`, `sleep_on_error` | Removed, they were never used: v2 never read `KAFKA_DEBUG`, `KAFKA_PARTITION` or `KAFKA_ERROR_SLEEP`. Remove them from the `.env` and deployment files. Don't turn `KAFKA_DEBUG` into the librdkafka `debug` option, since that would enable debug logging the application never had. |
| `cache_driver` (`KAFKA_CACHE_DRIVER`, then `CACHE_DRIVER`, then `CACHE_STORE`, then `database`) | `cache_store`, at the top level of the file. It reads `KAFKA_CACHE_STORE`, and defaults to the default cache store of the application. |
| `message_id_key` (`laravel-kafka::message-id`) | Unchanged, at the top level of the file. |

Renamed environment variables. Search for them case sensitively in the `.env` files, `.env.example`, `phpunit.xml` and deployment files, and rename them. The old names are no longer read:

| v2 | v3 |
| --- | --- |
| `KAFKA_MECHANISMS` | `KAFKA_MECHANISM` |
| `MESSAGE_ID_KEY` | `KAFKA_MESSAGE_ID_KEY`. Renaming it matters: otherwise the id header silently changes to the default one, and the applications consuming the messages no longer find it. |
| `KAFKA_CACHE_DRIVER` | `KAFKA_CACHE_STORE`. Without it, the store is now `config('cache.default')` instead of `CACHE_DRIVER`, then `CACHE_STORE`, then `database`. Check that it resolves to the store used before, and that it is shared between the servers running consumers, or set `KAFKA_CACHE_STORE`. |

Application code reading the v2 keys, such as `config('kafka.brokers')`, must read the new ones, such as `config('kafka.connections.default.brokers')`.

librdkafka option names contain dots, so write them as array keys of the `options` arrays. Don't set them with the dot notation of `config()`, which would nest them.

Behavior changes:

- The default consumer group is the slug of `APP_NAME` instead of `group`. To keep the previous group, use `env('KAFKA_CONSUMER_GROUP_ID', 'group')` in the published file, and add `KAFKA_CONSUMER_GROUP_ID=group` to `.env.example`.
- When a SASL username is set, SASL is always used: `PLAINTEXT` or no protocol becomes `SASL_PLAINTEXT`, and `SSL` becomes `SASL_SSL`. In v2, the credentials were ignored unless the protocol was already a SASL one.
- The producer and every consumer use the connection SASL configuration. In v2, only the `kafka:consume` command did.
- Connections can set `producer.serializer` and `consumer.deserializer` class names.

## Publishing

Search for: `Kafka::publish(`, `Kafka::asyncPublish(`, `Kafka::publishAsync(`, `Kafka::fresh(`, `withKafkaKey(`, `usingSerializer(`, `withBodyKey(`, `forgetBodyKey(`, `withConfigOption`, `withTransactionalId(`, `withDebugEnabled(`, `withDebugDisabled(`, `withFlushRetries(`, `withFlushTimeout(`, `withFlushCallback(`, `transactional(`, `->build()` on producers, `Junges\Kafka\Producers\Builder`, `MessageProducer`.

| v2 | v3 |
| --- | --- |
| `Kafka::publish('broker')->onTopic('orders')` | `Kafka::publish('orders')`. The argument is the topic now, and the brokers come from the connection. |
| `Kafka::publish()` (flushed each message) | `Kafka::publishSync('orders')` to keep flushing each message, or `Kafka::publish('orders')` to queue it. Both take the topic. Ask the user. |
| `Kafka::asyncPublish()`, `Kafka::publishAsync()` | `Kafka::publish()` |
| Publishing to another cluster, `Kafka::publish('other-broker:9092')` | Define a connection and use `Kafka::connection('name')->publish('topic')`. |
| `Kafka::fresh()->publish(...)` | `Kafka::publish(...)`. Every connection shares one producer. |
| `->withKafkaKey($key)` | `->withKey($key)` |
| `->usingSerializer($serializer)` | `->withSerializer($serializer)` |
| `->withBodyKey('id', 1)->withBodyKey('status', 'paid')` | `->withBody(['id' => 1, 'status' => 'paid'])`. `withBodyKey()` was removed from the pending message and from `Junges\Kafka\Message\Message`, and `forgetBodyKey()` from `Message`. When the calls add keys to the body of a message given to `withMessage()`, build that message with the complete body instead. |
| `->withConfigOption()`, `->withConfigOptions()`, `->withTransactionalId()` | The `producer.options` key of the connection. They then apply to every message published through it, so use a dedicated connection, with the same brokers, when only some messages need them. |
| `->withDebugEnabled()`, `->withDebugDisabled()` | The librdkafka `debug` option, such as `'debug' => 'all'`, in the `producer.options` key of the connection, or in `options` to debug consumers too. |
| `->withSasl(...)` on the producer | The `sasl` key of the connection. |
| `->withFlushRetries()`, `->withFlushTimeout()` | The `producer.flush_retries` and `producer.flush_timeout_ms` keys of the connection. |
| `->withFlushCallback(fn (array $messages) => ...)` | Listen to the `Junges\Kafka\Events\MessageDeliveryFailed` event, or register `Kafka::connection()->onDeliveryReport(...)`. |
| `->withErrorCb()`, `->withLogCb()` and the other callbacks on the producer | `Kafka::connection()->onError()`, `->onLog()`, see the callbacks section. Register them in a service provider, before the first publish. |
| `->transactional()` | Set a `transactional.id` in the producer options of a dedicated connection, and use `Kafka::connection('name')->transaction(fn ($connection) => ...)`, or `Kafka::transaction(...)` when it is the default connection. |
| `->build()` on the producer builder | `Kafka::connection()->producer()` |
| `$sent = ...->send(); if ($sent) { ... }` | `send()` returns `void`. Use `publishSync()` and remove the uses of the return value. In v2 and v3 alike, `send()` throws `Junges\Kafka\Exceptions\CouldNotPublishMessage` when the flush fails, so the `false` branch was never reached, and no `try`/`catch` is needed to keep the behavior. |

Behavior changes:

- `publish()` queues messages. They are flushed when the application terminates, after each queued job, before a consumer stores or commits an offset, and on `Kafka::flush()`. Failures at those moments are reported to the exception handler.
- The key, headers, body and topic set on a pending message are applied on top of the message given to `withMessage()`, in any order.
- A `Junges\Kafka\Message\Message` gets its id once, when it is created, and `toArray()` includes it.

## Consumers

Search for: `Kafka::consumer(`, `withConsumerGroupId(`, `usingDeserializer(`, `usingCommitterFactory(`, `withManualCommit(`, `withMaxMessages(`, `withMaxTime(`, `stopAfterLastMessage(`, `withSecurityProtocol(`, `withSasl(`, `withCommitBatchSize(`, `withMaxCommitRetries(`, `stopOnFailure(`, `withPartitionAssignmentCallback(`, `assignPartitionsWithOffsets(`, `Builder::create(`.

| v2 | v3 |
| --- | --- |
| `Kafka::consumer($topics, $group, $brokers)` | `Kafka::consumer($topics, $group)`. Use `Kafka::connection('name')->consumer(...)` for another cluster. `withBrokers()` also works, but the consumer keeps the SASL and security protocol of its connection, so prefer a connection when the cluster needs other credentials. |
| `->withConsumerGroupId('orders')` | `->withGroupId('orders')` |
| `->usingDeserializer($deserializer)` | `->withDeserializer($deserializer)` |
| `->usingCommitterFactory($factory)` | `->withCommitterFactory($factory)` |
| `->withManualCommit()` | `->withAutoCommit(false)` |
| `->withMaxMessages(100)` | `->stopAfterMessages(100)` |
| `->withMaxTime(3600)` | `->stopAfterSeconds(3600)` |
| `->stopAfterLastMessage()` | `->stopWhenEmpty()` |
| `->withSecurityProtocol('SSL')` | The `security_protocol` of the connection, or `->withOption('security.protocol', 'SSL')`. |
| `->withSasl(username: ..., password: ..., mechanisms: ...)` | `->withSasl(username: ..., password: ..., mechanism: ...)`. It also accepts the `Junges\Kafka\Config\SaslMechanism` and `SecurityProtocol` enums. |
| `new Sasl(mechanisms: ...)`, `$sasl->getMechanisms()` on `Junges\Kafka\Config\Sasl` | `new Sasl(mechanism: ...)`, `$sasl->getMechanism()`. Its `securityProtocol` argument and `getSecurityProtocol()` were removed, as the security protocol belongs to the connection. |
| `->withCommitBatchSize()`, `->withMaxCommitRetries()` | Remove them. Offsets are committed in the background, tune it with the `auto.commit.interval.ms` option. |
| `->stopOnFailure()` | Remove it, it is the default. |
| `->stopOnFailure(fn (Throwable $e) => ...)` | `->skipFailedMessages(fn (Throwable $e) => ! (...))`, negating the condition, as the closure now tells which failed messages are skipped. |
| No dead letter queue, relying on failed messages being skipped | `->skipFailedMessages()`, or `shouldSkipFailedMessage()` returning `true` in a consumer class, if the user wants to keep the v2 behavior. |
| `->withPartitionAssignmentCallback(fn ($partitions) => ...)` | `->onPartitionsAssigned(fn ($partitions) => ...)` |
| `->assignPartitionsWithOffsets(fn ($partitions) => ...)` | `->resolveOffsetsUsing(fn ($partitions) => ...)` |
| `Builder::create('broker', $topics, $group)` | `Kafka::consumer($topics, $group)`, or `Builder::create(Kafka::connection()->getConfig(), $topics, $group)`. |

Behavior changes:

- Without a dead letter queue, a failed message stops the consumer, which throws `Junges\Kafka\Exceptions\ConsumerException`, and the message is consumed again after a restart.
- Offsets are stored after processing and committed in the background every `auto.commit.interval.ms`, and when the consumer stops.
- The consumer is closed whenever `consume()` returns, so `getAssignedPartitions()` returns an empty array afterwards.
- A message that can't be sent to the dead letter queue stops the consumer without committing its offset.
- A message whose handler publishes a message that can't be delivered fails with `Junges\Kafka\Exceptions\CouldNotPublishMessage`, so it is retried, sent to the dead letter queue, skipped or stops the consumer, instead of being committed. If the user relied on those messages being committed anyway, add `->skipFailedMessages(fn (Throwable $e) => $e instanceof CouldNotPublishMessage)`, or return the same condition from `shouldSkipFailedMessage()` in a consumer class. Ask the user.

Unchanged: `subscribe()`, `withBrokers()`, `withHandler()`, `withDlq()`, `withMiddleware()` (which now also accepts a list, so replace array callables like `[$object, 'method']` with `$object->method(...)`), `withAutoCommit()`, `withRebalanceStrategy()`, `withOption()`, `withOptions()`, `assignPartitions()`, `beforeConsuming()`, `afterConsuming()`, `onStopConsuming()` and `build()`. The configuration callbacks stay on the consumer builder under their new names, see the callbacks section.

New features the user may want: `retryFailedMessages($times, backoffInMs: 1000)` or an array of backoffs, `onMessageFailed(fn ($message, $exception) => ...)`, `getAttempts()` on messages, and `Kafka::consumerMiddleware([...])` for global middlewares.

## Handlers and contracts

Search for: `MessageConsumer`, `ShouldQueue` in handlers, `extends Consumer`, `Contracts\Consumer`, `CallableConsumer`, `producerKey(`, `ConsumerBuilder`, `InteractsWithConfigCallbacks`, `getConsumer()`.

| v2 | v3 |
| --- | --- |
| `use Junges\Kafka\Contracts\MessageConsumer;` and `MessageConsumer $consumer` | `use Junges\Kafka\Contracts\Consumer;` and `Consumer $consumer` |
| `class OrderHandler extends \Junges\Kafka\Contracts\Consumer` with `handle(ConsumerMessage $message, MessageConsumer $consumer)` | `class OrderHandler implements \Junges\Kafka\Contracts\Handler` with `__invoke(ConsumerMessage $message, Consumer $consumer): void`, or a consumer class extending `Junges\Kafka\KafkaConsumer`. When the code moves into a consumer class, delete the old class once nothing references it. |
| Overriding `failed(string $message, string $topic, Throwable $exception)` | `failed(ConsumerMessage $message, Throwable $exception): void` on a consumer class, or `->onMessageFailed(...)` on the builder. It is a notification and can't prevent the failure handling. |
| Overriding `producerKey()` | Remove it. Dead letter queue messages keep their key. |
| Handlers implementing `Illuminate\Contracts\Queue\ShouldQueue`, with optional `onQueue()` and `onConnection()` methods | v3 ignores the interface and runs them in the consumer, without any error. Remove `ShouldQueue` and those methods, and dispatch a job from `__invoke()` with the data it needs, on the connection and queue the handler used, such as `ProcessOrder::dispatch($message->getBody())->onConnection('redis')->onQueue('orders')`. A handler without `onQueue()` used the queue named `default`. The offset is stored once the job is dispatched, as in v2, and the consumer middlewares run before the job is dispatched instead of inside it. Ask the user, see step 3 of the skill. |
| `Junges\Kafka\Consumers\CallableConsumer` | `Junges\Kafka\Consumers\MessageHandler` |
| `new Config(consumer: ...)`, `$config->getConsumer()` | `new Config(handler: ...)`, `$config->getHandler()` |
| Type hints on `Junges\Kafka\Contracts\ConsumerBuilder` | `Junges\Kafka\Consumers\Builder` |

## The kafka:consume command

Search for `kafka:consume` in code, Supervisor configurations and deployment files.

The `--topics`, `--consumer`, `--deserializer`, `--groupId`, `--commit`, `--dlq`, `--maxMessage`, `--maxTime` and `--securityProtocol` options were removed. Create a consumer class with `php artisan make:kafka-consumer OrdersConsumer`, which is created in `app/Kafka/Consumers`, and move the configuration into its methods:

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
        // The code of the v2 handler class
    }
}
```

Then replace `php artisan kafka:consume --topics=orders --consumer="App\Handlers\OrderHandler" --groupId=orders --dlq=orders-dlq` with `php artisan kafka:consume OrdersConsumer`. The argument is the class name in the `App\Kafka\Consumers` namespace, or a fully qualified class name, such as `"Domain\Orders\OrdersConsumer"`, for classes elsewhere. The v2 option names make the command fail. Remove `--maxMessage`: v2 ignored it, so its consumers never stopped after a number of messages, and `--max-messages` would add a limit they never had. Replace `--maxTime` with `--max-time`, and remove it when it was `0`, which meant no limit and is now rejected. The new `--stop-when-empty` option stops the consumer once there are no messages left. Move `--deserializer` to the `consumer.deserializer` key of the connection, or to `$builder->withDeserializer()` in `configure()`, and `--securityProtocol` to the `security_protocol` key of the connection. Drop `--commit`.

When the invocation had no `--groupId`, the consumer class must return `'anonymous'` from `group()`. v2 ran those consumers in the `anonymous` group, whatever `KAFKA_CONSUMER_GROUP_ID` was set to, and a consumer class without `group()` uses the group of the connection, which has no committed offsets.

The v2 command always auto committed, ignoring `KAFKA_AUTO_COMMIT`. When the application sets it to `false`, call `$builder->withAutoCommit()` in `configure()`.

Other methods of consumer classes: `connection()`, `tries()` (total attempts including the first, like a job's `$tries`, default 1), `backoff()` (seconds, like a job's backoff), `shouldSkipFailedMessage(Throwable $exception)`, `middleware()`, `failed()`, and `configure(Builder $builder): void` for anything else, which changes the builder in place and returns nothing. Consumer classes are resolved from the container, so their constructor can receive dependencies.

## The kafka:restart command

The `kafka:restart-consumers` command was renamed to `kafka:restart`. Search for it in deployment scripts, CI configurations and `composer.json` scripts, and replace it. It still restarts every consumer when called without arguments.

## Configuration callbacks

The callbacks are renamed on the consumer builder, with the same signatures, and move to the connection for producers.

Search for: `withErrorCb(`, `withLogCb(`, `withStatsCb(`, `withRebalanceCb(`, `withOffsetCommitCb(`, `withOAuthBearerTokenRefreshCallback(`, `withDrMsgCb(`, `withConsumeCb(`.

| v2 | v3 |
| --- | --- |
| `withErrorCb()` | `onError()` |
| `withLogCb()` | `onLog()` |
| `withStatsCb()` | `onStatistics()` |
| `withRebalanceCb()` | `onRebalance()`. It can't be combined with `onPartitionsAssigned()` or `resolveOffsetsUsing()`. |
| `withOffsetCommitCb()` | `onOffsetCommit()` |
| `withOAuthBearerTokenRefreshCallback()` | `onOAuthBearerTokenRefresh()` |
| `withDrMsgCb()` | `Kafka::connection()->onDeliveryReport()` |
| `withConsumeCb()` | Remove it, it was never called. |

## Middlewares

Search for: `implements Middleware`, `withMiddleware(`.

- Add the `mixed` return type: `public function __invoke(ConsumerMessage $message, callable $next): mixed`.
- Middleware classes given by name are resolved from the container once per consumer, so the same instance handles every message. Move state about a single message out of their properties.

## Committers, messages and serializers

Search for: `implements Committer`, `CommitterFactory`, `commitMessage(`, `commitDlq(`, `BatchCommitter`, `RetryableCommitter`, `SeekToCurrentErrorCommitter`, `implements ConsumerMessage`, `implements ProducerMessage`, `implements KafkaMessage`, `implements MessageDeserializer`, `implements \Junges\Kafka\Contracts\Producer`, `getKafkaErrorCode(`, `setTopicName(`, `RetryableHandler`, `RetryStrategy`, `Retryable`, `Sleeper`, `Contracts\Logger`.

| v2 | v3 |
| --- | --- |
| `commitMessage()` and `commitDlq()` on custom committers | Remove them. Committers only handle `commit()` and `commitAsync()`, typed `ConsumerMessage\|Message\|array\|null $messageOrOffsets = null`. |
| Commit errors logged with the `COMMIT_ERROR` prefix | No longer logged. `commit()` and `commitAsync()` throw the original exception, which fails the message when the handler does not catch it. Log it in the handler, or listen to `OffsetCommitFailed`. |
| `BatchCommitter`, `RetryableCommitter`, `SeekToCurrentErrorCommitter` | Removed. Use `retryFailedMessages()` or a dead letter queue for failures. |
| Custom `KafkaMessage` implementations | `getHeaders(): array` and `getBody(): mixed`. |
| Custom `ConsumerMessage` implementations | Add `getAttempts(): int`, `withAttempts(int $attempts): static` and `withHeaders(array $headers): static`. |
| Custom implementations of `Junges\Kafka\Contracts\Producer` | `produce()` returns `void` and accepts an optional `?MessageSerializer $serializer = null`, `flush()` returns `void`, and add `produceSync(ProducerMessage $message, ?MessageSerializer $serializer = null): void`, which delivers the message right away and throws `CouldNotPublishMessage` when it is not delivered, and `hasFatalError(): bool`, which returns whether librdkafka can no longer use the producer. Delivery failures of a custom implementation are not tracked; to keep them, extend `Junges\Kafka\Producers\Producer` instead. The transaction methods take `?int $timeoutInMilliseconds = null`, where `null` uses the `producer.transaction_timeout_ms` of the connection. |
| Custom loggers bound to `Junges\Kafka\Contracts\Logger` | Removed, along with `Junges\Kafka\Logger`, which wrote consumer errors to the standard output as JSON. Remove the binding. Failed messages are reported through the Laravel exception handler, with the topic, partition and offset in the `kafka` log context, and retries dispatch `RetryingMessage`. To redact or log failures, use the exception handler or listen to `MessageFailed` and `RetryingMessage`. |
| `CouldNotPublishMessage::getKafkaErrorCode()` | `getCode()` |
| `$message->setTopicName($topic)` | `$message->onTopic($topic)` |
| `Junges\Kafka\Handlers\RetryableHandler` and retry strategies | `retryFailedMessages()` on the builder, or `tries()` and `backoff()` (in seconds) on consumer classes. As `tries()` counts the first attempt, N retries become `tries()` returning N + 1, and a backoff in milliseconds is divided by 1000. |

## Dead letter queue headers

Search for `kafka_throwable_` in code reading dead letter queue messages, and in tests asserting on the headers of `MessageSentToDlq`.

| v2 | v3 |
| --- | --- |
| `kafka_throwable_message` | `laravel-kafka::exception-message`, or `Junges\Kafka\Consumers\DeadLetterHeaders::EXCEPTION_MESSAGE` |
| `kafka_throwable_code` | `laravel-kafka::exception-code` (`DeadLetterHeaders::EXCEPTION_CODE`) |
| `kafka_throwable_class_name` | `laravel-kafka::exception-class` (`DeadLetterHeaders::EXCEPTION_CLASS`) |

Messages already in a dead letter queue keep the old headers. A consumer of a dead letter queue should read both names, falling back to the old one, until those messages are processed. Dead letters also carry new headers: the original topic, partition, offset and timestamp, the consumer group, the attempts and the failure time. Exception context can no longer overwrite them.

## Events

Search case sensitively for: `MessageSentToDLQ`, `StartedConsumingMessage`, `Events\CouldNotPublishMessage`, `CouldNotPublishMessage as`, imports grouped under `Junges\Kafka\Events\{`, `new MessageConsumed(`, `new MessageSkipped(`, `implements \Junges\Kafka\Contracts\Consumer`, `implements Consumer`.

| v2 | v3 |
| --- | --- |
| `Junges\Kafka\Events\MessageSentToDLQ` | `Junges\Kafka\Events\MessageSentToDlq`. Replace every occurrence: listeners registered for the old casing raise no error, they are just never called, as listeners are keyed by the exact class name. |
| `Junges\Kafka\Events\StartedConsumingMessage` | `Junges\Kafka\Events\ConsumingMessage` |
| `Junges\Kafka\Events\CouldNotPublishMessage`, the event, often imported with an alias | `Junges\Kafka\Events\PublishingFailed`. The `Junges\Kafka\Exceptions\CouldNotPublishMessage` exception keeps its name. |
| `$event->messageIdentifier` on `MessageSentToDlq` | `$event->getMessageIdentifier()` |
| `$event->headers` on `MessageSentToDlq`, read as the headers of the consumed message | `$event->message->getHeaders()`. `$event->headers` now holds the headers published to the dead letter queue, including the ones describing the failure. |
| Listening to `MessageSkipped` and `MessageSentToDlq` to be notified of failed messages | Optionally, listen to the new `MessageFailed` event, which is dispatched for every failed message. |
| Creating `ConsumingMessage`, `MessageConsumed` or `MessageSkipped`, for instance in tests | Pass the consumer as their last argument. |
| Custom implementations of `Junges\Kafka\Contracts\Consumer` | Add `pause()`, `resume()`, `getName()`, `getConnectionName()`, `getGroupId()` and `getTopics()`. |

## Tests

Search for: `Kafka::fake(`, `shouldReceiveMessages(`, `assertPublished`, `new ConsumedMessage(`, `ProducerBuilderFake`, `new KafkaFake(`.

- The fake records published messages when `send()` is called, with both `publish()` and `publishSync()`, so the publishing assertions keep working without changes.
- Optionally, `Kafka::assertPublishedOn('topic', null, fn ($message) => ...)` can be written `Kafka::assertPublishedOn('topic', fn ($message) => ...)`. The `$expectedMessage` parameter was renamed to `$expected`. When a message and a callback are both given, a published message must match both.
- New assertions: `assertNotPublished()` and `assertNothingPublishedOn($topic)`.
- `new ConsumedMessage(topicName: 'orders', body: [...])` is enough, the other arguments have defaults.
- Faked consumers handle failures like real ones: a failing handler without a dead letter queue makes `consume()` throw `ConsumerException`, with the handler exception in `getPrevious()`. Update tests that expected the handler exception itself, or add `skipFailedMessages()` to the consumer.
- Messages a faked consumer sends to its dead letter queue are recorded as published. Tests of consumers with a dead letter queue that call `assertNothingPublished()` or `assertPublishedTimes()` must account for them, or use `assertNothingPublishedOn()` and `assertPublishedOnTimes()` with the topic they care about.
- Faked consumers give messages without an id a new one, like real consumers. Tests comparing the handled message with the one given to `shouldReceiveMessages()` must ignore the id header.
- `ProducerBuilderFake` was removed and `KafkaFake` has no constructor arguments.
- Consumer classes are tested with `Kafka::consumerFor(OrdersConsumer::class)->build()->consume()` after `Kafka::fake()` and `Kafka::shouldReceiveMessages([...])`.
