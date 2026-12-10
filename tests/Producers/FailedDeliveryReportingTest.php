<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Producers;

use Illuminate\Contracts\Queue\Job;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\Exceptions;
use Junges\Kafka\Exceptions\CouldNotPublishMessage;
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

        Kafka::publish('invoices')->withBody(['order' => 1])->send();

        Exceptions::assertNothingReported();

        $this->app->terminate();

        Exceptions::assertReported(fn (CouldNotPublishMessage $exception) => $exception->getCode() === RD_KAFKA_RESP_ERR_TOPIC_AUTHORIZATION_FAILED
            && str_contains($exception->getMessage(), '[invoices]'));
    }

    #[Test]
    public function messages_kafka_does_not_deliver_are_reported_after_each_queued_job(): void
    {
        $this->rejectNextDeliveriesTo('invoices');

        Kafka::publish('invoices')->withBody(['order' => 1])->send();

        event(new JobProcessed('sync', m::mock(Job::class)));

        Exceptions::assertReported(CouldNotPublishMessage::class);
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
        } catch (CouldNotPublishMessage) {
        }

        $this->app->terminate();

        Exceptions::assertNothingReported();
    }
}
