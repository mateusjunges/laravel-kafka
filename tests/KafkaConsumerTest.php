<?php declare(strict_types=1);

namespace Junges\Kafka\Tests;

use Closure;
use InvalidArgumentException;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Message\ConsumedMessage;
use Junges\Kafka\Tests\Fakes\FakeKafkaConsumer;
use PHPUnit\Framework\Attributes\Test;
use stdClass;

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
        $this->assertTrue($this->getPropertyWithReflection('skipFailedMessages', $builder));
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
        $this->assertFalse($this->getPropertyWithReflection('skipFailedMessages', $builder));
        $this->assertSame(0, $this->getPropertyWithReflection('failedMessageRetries', $builder), 'A message is tried once by default.');
    }

    #[Test]
    public function an_array_backoff_sets_the_seconds_to_wait_before_each_retry(): void
    {
        $builder = Kafka::consumerFor(new FakeKafkaConsumer(['tries' => 4, 'backoff' => [1, 5, 10]]));

        $this->assertSame([1000, 5000, 10000], $this->getPropertyWithReflection('failedMessageRetryBackoff', $builder));
    }

    #[Test]
    public function a_consumer_must_try_each_message_at_least_once(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The ['.FakeKafkaConsumer::class.'] consumer must try each message at least once, [0] given.');

        Kafka::consumerFor(new FakeKafkaConsumer(['tries' => 0]));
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
    public function it_uses_the_default_dead_letter_queue_name_when_dlq_is_true(): void
    {
        $consumer = new FakeKafkaConsumer(['dlq' => true]);

        $config = $this->getPropertyWithReflection('config', Kafka::consumerFor($consumer)->build());

        $this->assertSame('orders-dlq', $config->getDlq());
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
