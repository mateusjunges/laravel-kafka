<?php declare(strict_types=1);

namespace Junges\Kafka\Tests;

use Closure;
use Illuminate\Support\Sleep;
use InvalidArgumentException;
use Junges\Kafka\Consumers\Builder;
use Junges\Kafka\Contracts\Consumer;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Exceptions\ConsumerException;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\KafkaConsumer;
use Junges\Kafka\Message\ConsumedMessage;
use Junges\Kafka\Tests\Fakes\FakeKafkaConsumer;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use stdClass;
use Throwable;

final class KafkaConsumerTest extends LaravelKafkaTestCase
{
    #[Test]
    public function it_builds_a_consumer_from_the_class_methods(): void
    {
        config(['kafka.connections.analytics' => [
            'brokers' => 'analytics:9092',
            'consumer' => ['group_id' => 'analytics-group'],
        ]]);

        $consumer = new FakeKafkaConsumer([
            'connection' => 'analytics',
            'group' => 'orders-group',
            'tries' => 4,
            'backoff' => 2,
            'dlq' => 'orders-failed',
            'skipFailedMessages' => true,
        ]);

        $builder = Kafka::consumerFor($consumer);

        $this->assertSame(['orders'], $this->getPropertyWithReflection('topics', $builder));
        $this->assertSame('analytics:9092', $this->getPropertyWithReflection('brokers', $builder));
        $this->assertSame('orders-group', $this->getPropertyWithReflection('groupId', $builder));
        $this->assertSame(3, $this->getPropertyWithReflection('failedMessageRetries', $builder));
        $this->assertSame(2000, $this->getPropertyWithReflection('failedMessageRetryBackoff', $builder), 'The backoff is in seconds.');
        $this->assertSame('orders-failed', $this->getPropertyWithReflection('dlq', $builder));
        $this->assertTrue($this->getPropertyWithReflection('skipFailedMessages', $builder)(new RuntimeException));
        $this->assertCount(1, $this->getPropertyWithReflection('middlewares', $builder));
        $this->assertTrue($consumer->configured);
        $this->assertSame(600000, $this->getPropertyWithReflection('options', $builder)['max.poll.interval.ms']);
        $this->assertInstanceOf(Closure::class, $this->getPropertyWithReflection('onMessageFailed', $builder));
    }

    #[Test]
    public function it_uses_the_connection_defaults_when_methods_are_not_overridden(): void
    {
        $builder = Kafka::consumerFor(new FakeKafkaConsumer);

        $this->assertSame('localhost:9092', $this->getPropertyWithReflection('brokers', $builder));
        $this->assertSame('group', $this->getPropertyWithReflection('groupId', $builder));
        $this->assertNull($this->getPropertyWithReflection('dlq', $builder));
        $this->assertFalse($this->getPropertyWithReflection('skipFailedMessages', $builder)(new RuntimeException));
        $this->assertSame(0, $this->getPropertyWithReflection('failedMessageRetries', $builder), 'A message is tried once by default.');
    }

    #[Test]
    public function an_array_backoff_sets_the_seconds_to_wait_before_each_retry(): void
    {
        $builder = Kafka::consumerFor(new FakeKafkaConsumer(['tries' => 4, 'backoff' => [1, 5, 10]]));

        $this->assertSame([1000, 5000, 10000], $this->getPropertyWithReflection('failedMessageRetryBackoff', $builder));
    }

    #[Test]
    #[TestWith([0])]
    #[TestWith([-1])]
    public function a_consumer_must_try_each_message_at_least_once(int $tries): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The ['.FakeKafkaConsumer::class."] consumer must try each message at least once, [{$tries}] given.");

        Kafka::consumerFor(new FakeKafkaConsumer(['tries' => $tries]));
    }

    #[Test]
    #[TestWith([-5, '-5'])]
    #[TestWith([[1, -1], '-1'])]
    #[TestWith([[1, '5'], "'5'"])]
    public function the_backoff_must_be_made_of_non_negative_whole_seconds(int|array $backoff, string $invalid): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The backoff of the ['.FakeKafkaConsumer::class."] consumer must be made of non negative whole numbers of seconds, [{$invalid}] given.");

        Kafka::consumerFor(new FakeKafkaConsumer(['tries' => 2, 'backoff' => $backoff]));
    }

    #[Test]
    public function the_consumer_waits_for_the_backoff_in_seconds_and_repeats_its_last_value(): void
    {
        Sleep::fake();
        Kafka::fake();
        Kafka::shouldReceiveMessages(new ConsumedMessage('orders', body: ['fails']));

        $consumer = new FakeKafkaConsumer(['tries' => 4, 'backoff' => [1, 5], 'failingOffsets' => [0], 'skipFailedMessages' => true]);

        Kafka::consumerFor($consumer)->build()->consume();

        Sleep::assertSequence([Sleep::for(1)->second(), Sleep::for(5)->seconds(), Sleep::for(5)->seconds()]);
    }

    #[Test]
    public function the_configure_method_changes_the_builder_without_returning_it(): void
    {
        $consumer = new FakeKafkaConsumer([
            'configure' => function (Builder $builder): void {
                $builder->withOption('fetch.min.bytes', 1024);
            },
        ]);

        $builder = Kafka::consumerFor($consumer);

        $this->assertSame(1024, $this->getPropertyWithReflection('options', $builder)['fetch.min.bytes']);
    }

    #[Test]
    public function the_configure_method_can_replace_the_retries_of_the_class(): void
    {
        $consumer = new FakeKafkaConsumer([
            'tries' => 4,
            'backoff' => 2,
            'configure' => fn (Builder $builder) => $builder->retryFailedMessages(1, backoffInMs: 250),
        ]);

        $builder = Kafka::consumerFor($consumer);

        $this->assertSame(1, $this->getPropertyWithReflection('failedMessageRetries', $builder));
        $this->assertSame(250, $this->getPropertyWithReflection('failedMessageRetryBackoff', $builder));
    }

    #[Test]
    public function the_handler_is_called_as_many_times_as_the_consumer_tries(): void
    {
        Kafka::fake();
        Kafka::shouldReceiveMessages(new ConsumedMessage('orders', body: ['fails']));

        $consumer = new FakeKafkaConsumer(['tries' => 3, 'failingOffsets' => [0], 'skipFailedMessages' => true]);

        Kafka::consumerFor($consumer)->build()->consume();

        $this->assertSame([1, 2, 3], array_map(fn (ConsumerMessage $message) => $message->getAttempts(), $consumer->handled));
    }

    #[Test]
    public function the_consumer_class_decides_which_failed_messages_are_skipped(): void
    {
        Kafka::fake();
        Kafka::shouldReceiveMessages([
            new ConsumedMessage('orders', body: ['fails'], offset: 0),
            new ConsumedMessage('orders', body: ['works'], offset: 1),
        ]);

        $exceptions = [];

        $consumer = new FakeKafkaConsumer([
            'failingOffsets' => [0],
            'skipFailedMessages' => function (Throwable $exception) use (&$exceptions) {
                $exceptions[] = $exception;

                return $exception instanceof RuntimeException;
            },
        ]);

        Kafka::consumerFor($consumer)->build()->consume();

        $this->assertCount(2, $consumer->handled, 'The failed message is skipped and the next one is handled.');
        $this->assertCount(1, $exceptions);
        $this->assertSame('The message at offset [0] failed.', $exceptions[0]->getMessage());
    }

    #[Test]
    public function the_consumer_stops_when_the_consumer_class_does_not_skip_the_failure(): void
    {
        Kafka::fake();
        Kafka::shouldReceiveMessages([
            new ConsumedMessage('orders', body: ['fails'], offset: 0),
            new ConsumedMessage('orders', body: ['works'], offset: 1),
        ]);

        $consumer = new FakeKafkaConsumer([
            'failingOffsets' => [0],
            'skipFailedMessages' => fn (Throwable $exception) => $exception instanceof LogicException,
        ]);

        try {
            Kafka::consumerFor($consumer)->build()->consume();
            $this->fail('The consumer should stop on the failed message.');
        } catch (ConsumerException) {
            $this->assertCount(1, $consumer->handled);
        }
    }

    #[Test]
    public function consumer_classes_do_not_skip_failed_messages_by_default(): void
    {
        $consumer = new class extends KafkaConsumer
        {
            public function topics(): array
            {
                return ['orders'];
            }

            public function handle(ConsumerMessage $message, Consumer $consumer): void {}
        };

        $this->assertFalse($this->getPropertyWithReflection('skipFailedMessages', Kafka::consumerFor($consumer))(new RuntimeException));
    }

    #[Test]
    public function the_consumer_class_is_asked_once_after_the_last_try_with_the_last_exception(): void
    {
        Kafka::fake();
        Kafka::shouldReceiveMessages(new ConsumedMessage('orders', body: ['fails']));

        $exceptions = [];

        $consumer = new FakeKafkaConsumer([
            'tries' => 3,
            'failingOffsets' => [0],
            'skipFailedMessages' => function (Throwable $exception) use (&$exceptions, &$consumer) {
                $exceptions[] = [$exception, count($consumer->handled)];

                return true;
            },
        ]);

        Kafka::consumerFor($consumer)->build()->consume();

        $this->assertCount(1, $exceptions);
        $this->assertSame(3, $exceptions[0][1], 'It is asked after the third try.');
    }

    #[Test]
    public function the_consumer_class_is_not_asked_when_the_message_goes_to_the_dead_letter_queue(): void
    {
        Kafka::fake();
        Kafka::shouldReceiveMessages(new ConsumedMessage('orders', body: ['fails']));

        $asked = false;

        $consumer = new FakeKafkaConsumer([
            'dlq' => 'orders-dlq',
            'failingOffsets' => [0],
            'skipFailedMessages' => function () use (&$asked) {
                $asked = true;

                return false;
            },
        ]);

        Kafka::consumerFor($consumer)->build()->consume();

        $this->assertFalse($asked, 'The message goes to the dead letter queue instead of stopping the consumer.');
    }

    #[Test]
    public function the_configure_method_can_replace_the_skipping_of_the_class(): void
    {
        $consumer = new FakeKafkaConsumer([
            'skipFailedMessages' => false,
            'configure' => fn (Builder $builder) => $builder->skipFailedMessages(),
        ]);

        $this->assertTrue($this->getPropertyWithReflection('skipFailedMessages', Kafka::consumerFor($consumer)));
    }

    #[Test]
    public function the_dead_letter_queue_is_the_topic_returned_by_the_class(): void
    {
        $consumer = new FakeKafkaConsumer(['dlq' => 'orders-failed']);

        $config = $this->getPropertyWithReflection('config', Kafka::consumerFor($consumer)->build());

        $this->assertSame('orders-failed', $config->getDlq());
    }

    #[Test]
    public function consumer_classes_do_not_use_a_dead_letter_queue_by_default(): void
    {
        $config = $this->getPropertyWithReflection('config', Kafka::consumerFor(new FakeKafkaConsumer)->build());

        $this->assertNull($config->getDlq());
    }

    #[Test]
    public function the_configure_method_can_name_the_dead_letter_queue_after_the_first_topic(): void
    {
        $consumer = new FakeKafkaConsumer(['configure' => fn (Builder $builder) => $builder->withDlq()]);

        $config = $this->getPropertyWithReflection('config', Kafka::consumerFor($consumer)->build());

        $this->assertSame('orders-dlq', $config->getDlq());
    }

    #[Test]
    public function it_rejects_a_blank_dead_letter_queue(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Kafka::consumerFor(new FakeKafkaConsumer(['dlq' => '']));
    }

    #[Test]
    public function it_resolves_consumer_classes_from_the_container(): void
    {
        $this->app->instance(FakeKafkaConsumer::class, $consumer = new FakeKafkaConsumer);

        Kafka::consumerFor(FakeKafkaConsumer::class);

        $this->assertTrue($consumer->configured);
    }

    #[Test]
    public function it_only_accepts_kafka_consumer_classes(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Kafka::consumerFor(stdClass::class);
    }

    #[Test]
    public function consumer_classes_can_be_tested_with_the_kafka_fake(): void
    {
        Kafka::fake();
        Kafka::shouldReceiveMessages([
            new ConsumedMessage('orders', 0, [], ['id' => 1], null, 0, null),
            new ConsumedMessage('orders', 0, [], ['id' => 2], null, 1, null),
        ]);

        $consumer = new FakeKafkaConsumer;

        Kafka::consumerFor($consumer)->build()->consume();

        $this->assertSame([1, 2], array_map(fn (ConsumerMessage $message) => $message->getBody()['id'], $consumer->handled));
        $this->assertSame(['middleware', 'middleware'], $consumer->middlewareCalls);
    }
}
