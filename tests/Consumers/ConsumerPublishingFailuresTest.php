<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Consumers;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Junges\Kafka\Contracts\Consumer;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Events\MessageConsumed;
use Junges\Kafka\Events\MessageFailed;
use Junges\Kafka\Events\MessageSkipped;
use Junges\Kafka\Exceptions\ConsumerException;
use Junges\Kafka\Exceptions\CouldNotPublishMessage;
use Junges\Kafka\Exceptions\MessageNotDelivered;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Tests\Concerns\RejectsDeliveries;
use Junges\Kafka\Tests\LaravelKafkaTestCase;
use Mockery as m;
use PHPUnit\Framework\Attributes\Test;
use RdKafka\KafkaConsumer;
use RdKafka\KafkaConsumerTopic;
use RdKafka\Message;

final class ConsumerPublishingFailuresTest extends LaravelKafkaTestCase
{
    use RejectsDeliveries;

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
    public function a_message_rejected_while_handling_a_message_is_not_reported_again_when_the_application_terminates(): void
    {
        Exceptions::fake();

        $this->rejectNextDeliveriesTo('invoices');
        $this->consumeOneMessage(storesOffset: false);

        try {
            Kafka::consumer(['orders'])
                ->stopAfterMessages(1)
                ->withHandler(fn () => Kafka::publish('invoices')->withBody(['order' => 1])->send())
                ->build()
                ->consume();
        } catch (ConsumerException) {
        }

        $this->app->terminate();

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(MessageNotDelivered::class);
    }

    #[Test]
    public function a_job_processed_while_handling_a_message_does_not_report_the_messages_the_handler_published(): void
    {
        Exceptions::fake();

        $this->rejectNextDeliveriesTo('invoices');
        $this->consumeOneMessage(storesOffset: false);

        try {
            Kafka::consumer(['orders'])
                ->stopAfterMessages(1)
                ->withHandler(function () {
                    Kafka::publish('invoices')->withBody(['order' => 1])->send();

                    // Like a job the handler dispatches to the sync queue, which flushes the producers once processed.
                    event(new JobProcessed('sync', m::mock(Job::class)));
                })
                ->build()
                ->consume();

            $this->fail('The published message was rejected, so the consumer should stop.');
        } catch (ConsumerException $exception) {
            $this->assertInstanceOf(MessageNotDelivered::class, $exception->getPrevious());
        }

        Exceptions::assertReportedCount(1);
    }

    #[Test]
    public function rejections_of_messages_published_outside_of_the_handler_are_reported_once_the_message_is_handled(): void
    {
        Exceptions::fake();
        Event::listen(MessageConsumed::class, fn () => Kafka::publish('invoices')->withBody(['order' => 1])->send());

        $this->rejectNextDeliveriesTo('invoices');
        $this->consumeOneMessage(storesOffset: true);

        Kafka::consumer(['orders'])
            ->stopAfterMessages(1)
            ->withHandler(fn () => null)
            ->build()
            ->consume();

        Exceptions::assertReported(fn (MessageNotDelivered $exception) => $exception->failure->topic === 'invoices');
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
    public function a_rejected_message_published_on_another_connection_fails_the_message(): void
    {
        config(['kafka.connections.billing' => config('kafka.connections.default')]);

        $this->rejectNextDeliveriesTo('invoices');
        $this->consumeOneMessage(storesOffset: false);

        try {
            Kafka::consumer(['orders'])
                ->stopAfterMessages(1)
                ->withHandler(function () {
                    Kafka::publish('audit')->withBody(['order' => 1])->send();
                    Kafka::connection('billing')->publish('invoices')->withBody(['order' => 1])->send();
                })
                ->build()
                ->consume();

            $this->fail('The message published on the billing connection was rejected, so the consumer should stop.');
        } catch (ConsumerException $exception) {
            $this->assertStringContainsString('[invoices]', $exception->getPrevious()->getMessage());
        }
    }

    #[Test]
    public function the_consumer_stops_without_retrying_when_the_published_messages_are_not_delivered_in_time(): void
    {
        Event::fake([MessageFailed::class]);
        config(['kafka.connections.default.producer' => ['flush_retries' => 1, 'flush_retry_sleep_ms' => 0]]);

        $this->rejectNextDeliveriesTo('invoices', times: 0, flushResult: RD_KAFKA_RESP_ERR__TIMED_OUT);
        $this->consumeOneMessage(storesOffset: false);

        $attempts = 0;

        try {
            Kafka::consumer(['orders'])
                ->stopAfterMessages(1)
                ->retryFailedMessages(2)
                ->skipFailedMessages()
                ->withHandler(function () use (&$attempts) {
                    $attempts++;

                    Kafka::publish('invoices')->withBody(['order' => 1])->send();
                })
                ->build()
                ->consume();

            $this->fail('The published message was not delivered in time, so the consumer should stop.');
        } catch (ConsumerException $exception) {
            $this->assertInstanceOf(CouldNotPublishMessage::class, $exception->getPrevious());
            $this->assertSame(RD_KAFKA_RESP_ERR__TIMED_OUT, $exception->getPrevious()->getCode());
        }

        $this->assertSame(1, $attempts);
        Event::assertNotDispatched(MessageFailed::class);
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
                ->withAutoCommit(false)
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
        Exceptions::fake();

        $this->rejectNextDeliveriesTo('invoices');
        $this->consumeOneMessage(storesOffset: true);

        // Queued before the message is handled, and rejected while the messages published by the handler are flushed.
        Kafka::publish('invoices')->withBody(['order' => 0])->send();

        Kafka::consumer(['orders'])
            ->stopAfterMessages(1)
            ->withHandler(fn () => Kafka::publish('invoices')->withBody(['order' => 1])->send())
            ->build()
            ->consume();

        // The message is stored, as asserted by the mocked consumer, and the rejection is reported instead.
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(MessageNotDelivered::class);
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
