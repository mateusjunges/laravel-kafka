<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Producers;

use Exception;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Exceptions;
use Junges\Kafka\Exceptions\CouldNotPublishMessage;
use Junges\Kafka\Exceptions\MessageNotDelivered;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Tests\Concerns\RejectsDeliveries;
use Junges\Kafka\Tests\LaravelKafkaTestCase;
use Mockery as m;
use Override;
use PHPUnit\Framework\Attributes\Test;

final class FailedDeliveryReportingTest extends LaravelKafkaTestCase
{
    use RejectsDeliveries;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Exceptions::fake();
    }

    #[Test]
    public function messages_kafka_does_not_deliver_are_reported_when_the_application_terminates(): void
    {
        $this->rejectNextDeliveriesTo('invoices');

        $message = Kafka::publish('invoices')->withKey('order-1')->withBody(['order' => 1]);
        $message->send();

        Exceptions::assertNothingReported();

        $this->app->terminate();

        Exceptions::assertReported(fn (MessageNotDelivered $exception) => $exception->getCode() === RD_KAFKA_RESP_ERR_TOPIC_AUTHORIZATION_FAILED
            && str_contains($exception->getMessage(), '[invoices]')
            && $exception->context() === [
                'connection' => 'default',
                'topic' => 'invoices',
                'partition' => 0,
                'key' => null,
                'message_id' => $message->getMessage()->getMessageIdentifier(),
                'error_code' => RD_KAFKA_RESP_ERR_TOPIC_AUTHORIZATION_FAILED,
            ]);
    }

    #[Test]
    public function messages_kafka_does_not_deliver_are_reported_after_each_queued_job(): void
    {
        $this->rejectNextDeliveriesTo('invoices', times: 2);

        Kafka::publish('invoices')->withBody(['order' => 1])->send();
        event(new JobProcessed('sync', m::mock(Job::class)));

        Exceptions::assertReportedCount(1);

        Kafka::publish('invoices')->withBody(['order' => 2])->send();
        event(new JobExceptionOccurred('sync', m::mock(Job::class), new Exception('The job failed.')));

        Exceptions::assertReportedCount(2);
    }

    #[Test]
    public function messages_kafka_does_not_deliver_are_reported_when_flushing(): void
    {
        $this->rejectNextDeliveriesTo('invoices');

        Kafka::publish('invoices')->withBody(['order' => 1])->send();
        Kafka::flush();

        Exceptions::assertReported(MessageNotDelivered::class);
    }

    #[Test]
    public function each_message_kafka_does_not_deliver_is_reported_once(): void
    {
        $this->rejectNextDeliveriesTo('invoices', times: 2);

        foreach (range(1, 3) as $order) {
            Kafka::publish('invoices')->withBody(['order' => $order])->send();
        }

        $this->app->terminate();
        $this->app->terminate();

        Exceptions::assertReportedCount(2);
    }

    #[Test]
    public function messages_published_synchronously_are_thrown_instead_of_reported(): void
    {
        $this->rejectNextDeliveriesTo('invoices');

        try {
            Kafka::publishSync('invoices')->withBody(['order' => 1])->send();

            $this->fail('The message was rejected, so publishing it should throw.');
        } catch (MessageNotDelivered) {
        }

        $this->app->terminate();

        Exceptions::assertNothingReported();
    }

    #[Test]
    public function a_connection_that_fails_to_flush_does_not_keep_the_others_from_being_flushed_and_reported(): void
    {
        config(['kafka.connections.billing' => config('kafka.connections.default')]);
        config(['kafka.connections.default.producer' => ['flush_retries' => 1, 'flush_retry_sleep_ms' => 0]]);

        // The producer of the default connection is created first, and its flush times out.
        $this->rejectNextDeliveriesTo('invoices', flushResult: [RD_KAFKA_RESP_ERR__TIMED_OUT]);

        Kafka::publish('audit')->withBody(['order' => 1])->send();
        Kafka::connection('billing')->publish('invoices')->withBody(['order' => 1])->send();

        $this->app->terminate();

        Exceptions::assertReportedCount(2);
        Exceptions::assertReported(fn (CouldNotPublishMessage $exception) => $exception->getCode() === RD_KAFKA_RESP_ERR__TIMED_OUT);
        Exceptions::assertReported(fn (MessageNotDelivered $exception) => $exception->failure->connection === 'billing');
    }
}
