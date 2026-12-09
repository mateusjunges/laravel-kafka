<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Consumers;

use Illuminate\Support\Facades\Event;
use Junges\Kafka\Contracts\Consumer;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Events\MessageSkipped;
use Junges\Kafka\Exceptions\ConsumerException;
use Junges\Kafka\Exceptions\CouldNotPublishMessage;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Tests\LaravelKafkaTestCase;
use Mockery as m;
use PHPUnit\Framework\Attributes\Test;
use RdKafka\KafkaConsumer;
use RdKafka\KafkaConsumerTopic;
use RdKafka\Message;
use RdKafka\Producer as KafkaProducer;
use RdKafka\ProducerTopic;
use ReflectionMethod;

final class ConsumerPublishingFailuresTest extends LaravelKafkaTestCase
{
    /** @var list<array{string, string|null}> The topic and opaque value of the messages queued on the producer, delivered or rejected when it is flushed. */
    private array $queued = [];

    /** @var array<string, int> How many of the next messages published to each topic Kafka rejects. */
    private array $rejections = [];

    #[Test]
    public function a_message_whose_published_message_is_rejected_stops_the_consumer_without_storing_its_offset(): void
    {
        $this->rejectNextDeliveriesTo('invoices');
        $this->consumeOneMessage(storesOffset: false);

        try {
            Kafka::consumer(['orders'])
                ->stopAfterMessages(1)
                ->withHandler(fn () => Kafka::publish('invoices')->withBody(['order' => 1])->send())
                ->build()
                ->consume();

            $this->fail('The published message was rejected, so the consumer should stop.');
        } catch (ConsumerException $exception) {
            $this->assertInstanceOf(CouldNotPublishMessage::class, $exception->getPrevious());
            $this->assertSame(RD_KAFKA_RESP_ERR_TOPIC_AUTHORIZATION_FAILED, $exception->getPrevious()->getCode());
            $this->assertStringContainsString('[invoices]', $exception->getPrevious()->getMessage());
        }
    }

    #[Test]
    public function the_handler_is_retried_when_its_published_message_is_rejected(): void
    {
        $this->rejectNextDeliveriesTo('invoices');
        $this->consumeOneMessage(storesOffset: true);

        $attempts = [];

        Kafka::consumer(['orders'])
            ->stopAfterMessages(1)
            ->retryFailedMessages(1)
            ->withHandler(function (ConsumerMessage $message) use (&$attempts) {
                $attempts[] = $message->getAttempts();

                Kafka::publish('invoices')->withBody(['order' => 1])->send();
            })
            ->build()
            ->consume();

        $this->assertSame([1, 2], $attempts);
    }

    #[Test]
    public function skip_failed_messages_receives_the_delivery_failure(): void
    {
        Event::fake([MessageSkipped::class]);

        $this->rejectNextDeliveriesTo('invoices');
        $this->consumeOneMessage(storesOffset: true);

        Kafka::consumer(['orders'])
            ->stopAfterMessages(1)
            ->skipFailedMessages(fn ($exception) => $exception instanceof CouldNotPublishMessage)
            ->withHandler(fn () => Kafka::publish('invoices')->withBody(['order' => 1])->send())
            ->build()
            ->consume();

        Event::assertDispatched(MessageSkipped::class, fn (MessageSkipped $event) => $event->throwable instanceof CouldNotPublishMessage);
    }

    #[Test]
    public function committing_throws_when_a_published_message_is_rejected(): void
    {
        $this->rejectNextDeliveriesTo('invoices');
        $this->consumeOneMessage(storesOffset: false, commits: false);

        $thrown = null;

        try {
            Kafka::consumer(['orders'])
                ->stopAfterMessages(1)
                ->withManualCommit()
                ->withHandler(function (ConsumerMessage $message, Consumer $consumer) use (&$thrown) {
                    Kafka::publish('invoices')->withBody(['order' => 1])->send();

                    try {
                        $consumer->commit($message);
                    } catch (CouldNotPublishMessage $exception) {
                        $thrown = $exception;

                        throw $exception;
                    }
                })
                ->build()
                ->consume();
        } catch (ConsumerException) {
        }

        $this->assertInstanceOf(CouldNotPublishMessage::class, $thrown);
    }

    #[Test]
    public function rejections_of_messages_queued_before_handling_do_not_fail_the_message(): void
    {
        $this->rejectNextDeliveriesTo('invoices');
        $this->consumeOneMessage(storesOffset: true);

        // Queued before the message is handled, and rejected while the messages published by the handler are flushed.
        Kafka::publish('invoices')->withBody(['order' => 0])->send();

        Kafka::consumer(['orders'])
            ->stopAfterMessages(1)
            ->withHandler(fn () => Kafka::publish('invoices')->withBody(['order' => 1])->send())
            ->build()
            ->consume();

        $this->assertNotNull(Kafka::connection()->failedDeliveryAfter(0));
    }

    /**
     * Mock the Kafka producer, which rejects the given number of messages published to the topic when it is flushed,
     * reporting their delivery to the producer of the default connection, as librdkafka does while flushing.
     */
    private function rejectNextDeliveriesTo(string $topic, int $times = 1): void
    {
        $this->rejections[$topic] = $times;

        $producer = m::mock(KafkaProducer::class);
        $producer->shouldReceive('poll');
        $producer->shouldReceive('newTopic')->andReturnUsing(function (string $name) {
            $topic = m::mock(ProducerTopic::class);
            $topic->shouldReceive('producev')->andReturnUsing(function (...$arguments) use ($name) {
                $this->queued[] = [$name, $arguments[6] ?? null];
            });

            return $topic;
        });
        $producer->shouldReceive('flush')->andReturnUsing(function () {
            foreach (array_splice($this->queued, 0) as [$name, $opaque]) {
                $report = new Message;
                $report->err = ($this->rejections[$name] ?? 0) > 0 ? RD_KAFKA_RESP_ERR_TOPIC_AUTHORIZATION_FAILED : RD_KAFKA_RESP_ERR_NO_ERROR;
                $report->topic_name = $name;
                $report->partition = 0;
                $report->offset = 0;
                $report->headers = [];
                $report->opaque = $opaque;

                if ($report->err !== RD_KAFKA_RESP_ERR_NO_ERROR) {
                    $this->rejections[$name]--;
                }

                $producer = Kafka::connection()->producer();
                (new ReflectionMethod($producer, 'handleDeliveryReport'))->invoke($producer, $report);
            }

            return RD_KAFKA_RESP_ERR_NO_ERROR;
        });

        $this->app->bind(KafkaProducer::class, fn () => $producer);
    }

    /** Mock the Kafka consumer to receive a single message from the "orders" topic. */
    private function consumeOneMessage(bool $storesOffset, bool $commits = true): void
    {
        $message = new Message;
        $message->err = RD_KAFKA_RESP_ERR_NO_ERROR;
        $message->topic_name = 'orders';
        $message->partition = 0;
        $message->offset = 0;
        $message->payload = json_encode(['order' => 1]);
        $message->key = null;
        $message->headers = [];

        $topic = m::mock(KafkaConsumerTopic::class);
        $storesOffset
            ? $topic->shouldReceive('offsetStore')->once()->with(0, 0)
            : $topic->shouldNotReceive('offsetStore');

        $consumer = m::mock(KafkaConsumer::class);
        $consumer->shouldReceive('subscribe');
        $consumer->shouldReceive('close');
        $consumer->shouldReceive('newTopic')->andReturn($topic);
        $consumer->shouldReceive('consume')->andReturn($message);
        $commits ? $consumer->shouldReceive('commit') : $consumer->shouldNotReceive('commit');

        $this->app->bind(KafkaConsumer::class, fn () => $consumer);
    }
}
