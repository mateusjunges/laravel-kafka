<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Console\Consumers;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Message\ConsumedMessage;
use Junges\Kafka\Tests\Fakes\FakeKafkaConsumer;
use Junges\Kafka\Tests\LaravelKafkaTestCase;
use PHPUnit\Framework\Attributes\Test;
use Throwable;

final class KafkaConsumerCommandTest extends LaravelKafkaTestCase
{
    #[Test]
    public function it_consumes_messages_using_a_consumer_class(): void
    {
        $consumer = $this->fakeConsumerReceiving(2);

        $this->artisan('kafka:consume', ['consumer' => FakeKafkaConsumer::class])->assertSuccessful();

        $this->assertCount(2, $consumer->handled);
    }

    #[Test]
    public function it_resolves_consumers_in_the_app_kafka_consumers_namespace(): void
    {
        class_alias(FakeKafkaConsumer::class, 'App\\Kafka\\Consumers\\OrdersConsumer');

        $consumer = $this->fakeConsumerReceiving(1);
        $this->app->instance('App\\Kafka\\Consumers\\OrdersConsumer', $consumer);

        $this->artisan('kafka:consume', ['consumer' => 'OrdersConsumer'])->assertSuccessful();

        $this->assertCount(1, $consumer->handled);
    }

    #[Test]
    public function it_stops_after_the_given_number_of_messages(): void
    {
        $consumer = $this->fakeConsumerReceiving(3);

        $this->artisan('kafka:consume', ['consumer' => FakeKafkaConsumer::class, '--max-messages' => 1])->assertSuccessful();

        $this->assertCount(1, $consumer->handled);
    }

    #[Test]
    public function it_fails_when_the_consumer_class_does_not_exist(): void
    {
        $this->artisan('kafka:consume', ['consumer' => 'MissingConsumer'])
            ->expectsOutputToContain('The consumer [MissingConsumer] does not exist')
            ->assertFailed();
    }

    #[Test]
    public function it_writes_a_line_for_each_message_and_why_the_consumer_stopped(): void
    {
        $this->fakeConsumerReceiving(2);

        $this->artisan('kafka:consume', ['consumer' => FakeKafkaConsumer::class])
            ->expectsOutputToContain('Consuming [orders] on the [default] connection')
            ->expectsOutputToContain('orders-0@0')
            ->expectsOutputToContain('orders-0@1')
            ->expectsOutputToContain('DONE')
            ->expectsOutputToContain('Consumer STOPPED')
            ->expectsOutputToContain('No messages left')
            ->assertSuccessful();
    }

    #[Test]
    public function it_writes_the_retries_and_the_outcome_of_failed_messages(): void
    {
        $this->fakeConsumerReceiving(1, new FakeKafkaConsumer(['failingOffsets' => [0], 'retries' => 1, 'skipFailedMessages' => true]));

        $this->artisan('kafka:consume', ['consumer' => FakeKafkaConsumer::class])
            ->expectsOutputToContain('RETRY')
            ->expectsOutputToContain('SKIPPED')
            ->assertSuccessful();
    }

    #[Test]
    public function it_writes_the_messages_sent_to_the_dead_letter_queue(): void
    {
        $this->fakeConsumerReceiving(1, new FakeKafkaConsumer(['failingOffsets' => [0], 'dlq' => 'orders-dlq']));

        $this->artisan('kafka:consume', ['consumer' => FakeKafkaConsumer::class])
            ->expectsOutputToContain('DLQ')
            ->assertSuccessful();
    }

    #[Test]
    public function it_fails_with_an_error_instead_of_throwing_when_a_failed_message_stops_the_consumer(): void
    {
        $this->fakeConsumerReceiving(2, new FakeKafkaConsumer(['failingOffsets' => [1]]));

        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $exception) use (&$reported) {
            $reported[] = $exception->getMessage();

            return false;
        });

        $this->artisan('kafka:consume', ['consumer' => FakeKafkaConsumer::class])
            ->expectsOutputToContain('FAIL')
            ->expectsOutputToContain('Consuming failed')
            ->expectsOutputToContain('Stopped consuming after the message at offset [1] of topic [orders] partition [0] failed.')
            ->assertFailed();

        $this->assertSame(['The message at offset [1] failed.'], $reported, 'The failure is reported once, by the consumer.');
    }

    #[Test]
    public function it_writes_nothing_when_quiet(): void
    {
        $this->fakeConsumerReceiving(1);

        $this->artisan('kafka:consume', ['consumer' => FakeKafkaConsumer::class, '--quiet' => true])
            ->doesntExpectOutputToContain('DONE')
            ->doesntExpectOutputToContain('Consuming [orders]')
            ->assertSuccessful();
    }

    private function fakeConsumerReceiving(int $messages, FakeKafkaConsumer $consumer = new FakeKafkaConsumer): FakeKafkaConsumer
    {
        Kafka::fake();
        Kafka::shouldReceiveMessages(array_map(
            fn (int $offset) => new ConsumedMessage('orders', 0, [], ['offset' => $offset], null, $offset, null),
            range(0, $messages - 1),
        ));

        $this->app->instance(FakeKafkaConsumer::class, $consumer);

        return $consumer;
    }
}
