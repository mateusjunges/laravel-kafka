<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Producers;

use Illuminate\Support\Facades\Event;
use Junges\Kafka\Config\Config;
use Junges\Kafka\Events\CouldNotPublishMessage as CouldNotPublishMessageEvent;
use Junges\Kafka\Events\KafkaErrorOccurred;
use Junges\Kafka\Events\MessageDelivered;
use Junges\Kafka\Events\MessageDeliveryFailed;
use Junges\Kafka\Events\MessagePublished;
use Junges\Kafka\Events\PublishingMessage;
use Junges\Kafka\Events\StatisticsReported;
use Junges\Kafka\Exceptions\CouldNotPublishMessage;
use Junges\Kafka\Message\Message;
use Junges\Kafka\Message\Serializers\JsonSerializer;
use Junges\Kafka\Producers\Producer;
use Junges\Kafka\Tests\LaravelKafkaTestCase;
use Mockery as m;
use PHPUnit\Framework\Attributes\Test;
use RdKafka\Message as RdKafkaMessage;
use RdKafka\Producer as KafkaProducer;
use RdKafka\ProducerTopic;
use ReflectionMethod;

final class ProducerTest extends LaravelKafkaTestCase
{
    #[Test]
    public function it_does_not_double_serialize_message_when_using_json_serializer(): void
    {
        $this->mockKafkaProducer();
        $producer = new Producer(new Config('broker', ['test-topic']), new JsonSerializer);
        $payload = ['key' => 'value'];

        $message = new Message(
            body: $payload,
        );
        $message->onTopic('test-topic');
        $producer->produce($message);
        $producer->produce($message);

        $this->assertSame($payload, $message->getBody());
    }

    #[Test]
    public function the_published_event_has_the_message_id_sent_to_kafka(): void
    {
        Event::fake();

        $sentHeaders = null;

        $topic = m::mock(ProducerTopic::class);
        $topic->shouldReceive('producev')->once()->withArgs(function (...$arguments) use (&$sentHeaders) {
            $sentHeaders = $arguments[4];

            return true;
        });

        $kafkaProducer = m::mock(KafkaProducer::class);
        $kafkaProducer->shouldReceive('newTopic')->andReturn($topic);
        $kafkaProducer->shouldReceive('poll');
        $kafkaProducer->shouldReceive('flush')->andReturn(RD_KAFKA_RESP_ERR_NO_ERROR);

        $this->app->bind(KafkaProducer::class, fn () => $kafkaProducer);

        $message = Message::create('test-topic')->withBody(['key' => 'value']);

        (new Producer(new Config('broker', ['test-topic'], connection: 'orders'), new JsonSerializer))->produce($message);

        $id = $sentHeaders[config('kafka.message_id_key')];

        $this->assertSame($message->getMessageIdentifier(), $id);
        Event::assertDispatched(MessagePublished::class, fn (MessagePublished $event) => $event->message->getMessageIdentifier() === $id && $event->connection === 'orders');
        Event::assertDispatched(PublishingMessage::class, fn (PublishingMessage $event) => $event->message->getMessageIdentifier() === $id && $event->connection === 'orders');
    }

    #[Test]
    public function it_dispatches_an_event_when_a_message_could_not_be_delivered(): void
    {
        Event::fake();
        $this->mockKafkaProducer();

        $producer = new Producer(new Config('broker', ['orders']), new JsonSerializer);
        $producer->produce($message = Message::create('test-topic'));

        $failed = new RdKafkaMessage;
        $failed->err = RD_KAFKA_RESP_ERR__MSG_TIMED_OUT;
        $failed->topic_name = 'orders';
        $failed->partition = 2;
        $failed->key = 'order-1';
        $failed->payload = '{"id":1}';
        $failed->headers = [];
        $failed->opaque = '0:'.$message->getMessageIdentifier();

        $this->reportDelivery($producer, $failed);

        Event::assertDispatched(MessageDeliveryFailed::class, fn (MessageDeliveryFailed $event) => $event->topic === 'orders'
            && $event->partition === 2
            && $event->key === 'order-1'
            && $event->payload === '{"id":1}'
            && $event->errorCode === RD_KAFKA_RESP_ERR__MSG_TIMED_OUT
            && $event->error === rd_kafka_err2str(RD_KAFKA_RESP_ERR__MSG_TIMED_OUT)
            && $event->getMessageIdentifier() === $message->getMessageIdentifier()
            && $event->connection === 'default');
    }

    #[Test]
    public function it_pulls_the_failed_deliveries_of_the_messages_queued_after_a_position(): void
    {
        Event::fake();
        $this->mockKafkaProducer();

        $producer = new Producer(new Config('broker', []), new JsonSerializer);

        foreach (range(1, 4) as $i) {
            $producer->produce(Message::create('test-topic'));
        }

        $this->assertSame(4, $producer->producedMessages());
        $this->assertSame([], $producer->pullFailedDeliveries());

        $this->reportDelivery($producer, $this->failedDelivery(RD_KAFKA_RESP_ERR__MSG_TIMED_OUT, position: 3));
        $this->reportDelivery($producer, $this->failedDelivery(RD_KAFKA_RESP_ERR_TOPIC_EXCEPTION, position: 1));
        $this->reportDelivery($producer, $this->failedDelivery(RD_KAFKA_RESP_ERR_MSG_SIZE_TOO_LARGE, position: 2));

        $this->assertSame(
            [RD_KAFKA_RESP_ERR_MSG_SIZE_TOO_LARGE, RD_KAFKA_RESP_ERR__MSG_TIMED_OUT],
            array_map(fn ($failure) => $failure->errorCode, $producer->pullFailedDeliveries(2)),
            'Failures are pulled in the order their messages were queued, ignoring the ones queued before the position.'
        );
        $this->assertSame([], $producer->pullFailedDeliveries(2), 'Pulled failures are forgotten.');
        $this->assertSame(
            [RD_KAFKA_RESP_ERR_TOPIC_EXCEPTION],
            array_map(fn ($failure) => $failure->errorCode, $producer->pullFailedDeliveries())
        );
    }

    #[Test]
    public function it_does_not_track_the_failures_of_messages_published_in_transactions(): void
    {
        Event::fake();
        $this->mockKafkaProducer();

        $producer = new Producer(new Config('broker', []), new JsonSerializer);
        $producer->transactionInitialized = true;
        $producer->produce(Message::create('test-topic'));

        // Committing the transaction fails instead, and the message of an aborted transaction fails as well.
        $this->reportDelivery($producer, $this->failedDelivery(RD_KAFKA_RESP_ERR__MSG_TIMED_OUT));

        $this->assertSame([], $producer->pullFailedDeliveries());
        Event::assertDispatched(MessageDeliveryFailed::class);
    }

    #[Test]
    public function it_dispatches_an_event_when_a_message_was_delivered(): void
    {
        Event::fake();
        $this->mockKafkaProducer();

        $producer = new Producer(new Config('broker', ['orders']), new JsonSerializer);
        $producer->produce($message = Message::create('test-topic'));

        $delivered = new RdKafkaMessage;
        $delivered->err = RD_KAFKA_RESP_ERR_NO_ERROR;
        $delivered->topic_name = 'orders';
        $delivered->partition = 2;
        $delivered->offset = 42;
        $delivered->key = 'order-1';
        $delivered->headers = [];
        $delivered->opaque = '0:'.$message->getMessageIdentifier();

        $this->reportDelivery($producer, $delivered);

        Event::assertNotDispatched(MessageDeliveryFailed::class);
        Event::assertDispatched(MessageDelivered::class, fn (MessageDelivered $event) => $event->topic === 'orders'
            && $event->partition === 2
            && $event->offset === 42
            && $event->key === 'order-1'
            && $event->getMessageIdentifier() === $message->getMessageIdentifier()
            && $event->connection === 'default');
    }

    #[Test]
    public function it_dispatches_statistics_and_calls_the_statistics_callback(): void
    {
        Event::fake();
        $this->mockKafkaProducer();

        $received = null;
        $callback = function (mixed $kafka, string $json) use (&$received) {
            $received = $json;
        };

        $producer = new Producer(new Config('broker', [], callbacks: ['setStatsCb' => $callback], connection: 'analytics'), new JsonSerializer);

        (new ReflectionMethod($producer, 'handleStatistics'))->invoke($producer, null, '{"type":"producer","txmsgs":3}', 30, $callback);

        $this->assertSame('{"type":"producer","txmsgs":3}', $received);
        Event::assertDispatched(StatisticsReported::class, fn (StatisticsReported $event) => $event->statistics === ['type' => 'producer', 'txmsgs' => 3]
            && $event->connection === 'analytics'
            && $event->consumer === null);
    }

    #[Test]
    public function it_dispatches_errors_reported_by_librdkafka(): void
    {
        Event::fake();
        $this->mockKafkaProducer();

        $producer = new Producer(new Config('broker', []), new JsonSerializer);

        (new ReflectionMethod($producer, 'handleError'))->invoke($producer, null, RD_KAFKA_RESP_ERR__ALL_BROKERS_DOWN, 'All brokers are down', null);

        Event::assertDispatched(KafkaErrorOccurred::class, fn (KafkaErrorOccurred $event) => $event->errorCode === RD_KAFKA_RESP_ERR__ALL_BROKERS_DOWN
            && $event->connection === 'default'
            && $event->consumer === null);
    }

    #[Test]
    public function it_throws_when_a_message_published_synchronously_is_not_delivered(): void
    {
        Event::fake();

        $producer = null;
        $this->mockKafkaProducerReportingOnFlush(function () use (&$producer) {
            $this->reportDelivery($producer, $this->failedDelivery(RD_KAFKA_RESP_ERR_TOPIC_EXCEPTION));
        });

        $producer = new Producer(new Config('broker', [], connection: 'orders'), new JsonSerializer);

        try {
            $producer->produceSync(Message::create('invalid topic!'));

            $this->fail('The message was not delivered, so an exception should be thrown.');
        } catch (CouldNotPublishMessage $exception) {
            $this->assertSame(RD_KAFKA_RESP_ERR_TOPIC_EXCEPTION, $exception->getCode());
            $this->assertStringContainsString(rd_kafka_err2str(RD_KAFKA_RESP_ERR_TOPIC_EXCEPTION), $exception->getMessage());
        }

        Event::assertDispatched(MessageDeliveryFailed::class);
        Event::assertDispatched(CouldNotPublishMessageEvent::class, fn (CouldNotPublishMessageEvent $event) => $event->errorCode === RD_KAFKA_RESP_ERR_TOPIC_EXCEPTION
            && $event->throwable === $exception
            && $event->connection === 'orders');
    }

    #[Test]
    public function delivery_failures_of_messages_published_asynchronously_are_only_dispatched(): void
    {
        Event::fake();

        $producer = null;
        $failures = 1;
        $this->mockKafkaProducerReportingOnFlush(function () use (&$producer, &$failures) {
            if ($failures-- > 0) {
                $this->reportDelivery($producer, $this->failedDelivery(RD_KAFKA_RESP_ERR__MSG_TIMED_OUT));
            }
        });

        $producer = new Producer(new Config('broker', []), new JsonSerializer);

        $producer->produce(Message::create('orders'));
        $producer->flush();

        // The failure of the asynchronous message is not attributed to the next synchronous one.
        $producer->produceSync(Message::create('orders'));

        Event::assertDispatchedTimes(MessageDeliveryFailed::class, 1);
        Event::assertNotDispatched(CouldNotPublishMessageEvent::class);
    }

    #[Test]
    public function producer_events_are_dispatched_to_their_listeners(): void
    {
        $this->mockKafkaProducer();

        $dispatched = [];
        Event::listen(PublishingMessage::class, function () use (&$dispatched) {
            $dispatched[] = PublishingMessage::class;
        });
        Event::listen(MessagePublished::class, function () use (&$dispatched) {
            $dispatched[] = MessagePublished::class;
        });

        $producer = new Producer(new Config('broker', []), new JsonSerializer);
        $producer->produce(Message::create('test-topic'));

        $this->assertSame([PublishingMessage::class, MessagePublished::class], $dispatched);
    }

    #[Test]
    public function producer_events_are_dispatched_to_wildcard_listeners(): void
    {
        $this->mockKafkaProducer();

        $dispatched = [];
        Event::listen('Junges\\Kafka\\Events\\*', function (string $event) use (&$dispatched) {
            $dispatched[] = $event;
        });

        $producer = new Producer(new Config('broker', []), new JsonSerializer);
        $producer->produce(Message::create('test-topic'));

        $this->assertSame([PublishingMessage::class, MessagePublished::class], $dispatched);
    }

    #[Test]
    public function delivered_messages_are_dispatched_to_their_listeners(): void
    {
        $this->mockKafkaProducer();

        $delivered = [];
        Event::listen(MessageDelivered::class, function (MessageDelivered $event) use (&$delivered) {
            $delivered[] = $event->offset;
        });

        $producer = new Producer(new Config('broker', []), new JsonSerializer);

        $report = new RdKafkaMessage;
        $report->err = RD_KAFKA_RESP_ERR_NO_ERROR;
        $report->topic_name = 'orders';
        $report->partition = 0;
        $report->offset = 7;
        $report->opaque = '0';

        $this->reportDelivery($producer, $report);

        $this->assertSame([7], $delivered);
    }

    #[Test]
    public function producer_events_are_dispatched_when_other_events_are_faked(): void
    {
        Event::fake([KafkaErrorOccurred::class]);
        $this->mockKafkaProducer();

        $dispatched = [];
        Event::listen(MessagePublished::class, function () use (&$dispatched) {
            $dispatched[] = MessagePublished::class;
        });

        (new Producer(new Config('broker', []), new JsonSerializer))->produce(Message::create('test-topic'));

        $this->assertSame([MessagePublished::class], $dispatched);
    }

    /** Mock the Kafka producer, running the callback when it is flushed, where librdkafka serves the delivery reports. */
    private function mockKafkaProducerReportingOnFlush(callable $onFlush): void
    {
        $topic = m::mock(ProducerTopic::class);
        $topic->shouldReceive('producev');

        $kafkaProducer = m::mock(KafkaProducer::class);
        $kafkaProducer->shouldReceive('newTopic')->andReturn($topic);
        $kafkaProducer->shouldReceive('poll');
        $kafkaProducer->shouldReceive('flush')->andReturnUsing(function () use ($onFlush) {
            $onFlush();

            return RD_KAFKA_RESP_ERR_NO_ERROR;
        });

        $this->app->bind(KafkaProducer::class, fn () => $kafkaProducer);
    }

    private function failedDelivery(int $error, int $position = 0): RdKafkaMessage
    {
        $message = new RdKafkaMessage;
        $message->err = $error;
        $message->topic_name = 'orders';
        $message->partition = 0;
        $message->headers = [];
        $message->opaque = (string) $position;

        return $message;
    }

    private function reportDelivery(Producer $producer, RdKafkaMessage $message): void
    {
        (new ReflectionMethod($producer, 'handleDeliveryReport'))->invoke($producer, $message);
    }
}
