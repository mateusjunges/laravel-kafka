<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Producers;

use Junges\Kafka\Contracts\MessageSerializer;
use Junges\Kafka\Contracts\Producer as ProducerContract;
use Junges\Kafka\Contracts\ProducerMessage;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Producers\Producer;
use Junges\Kafka\Tests\LaravelKafkaTestCase;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class CustomProducerTest extends LaravelKafkaTestCase
{
    #[Test]
    public function a_producer_implementing_only_the_contract_can_publish_messages(): void
    {
        $producer = new class implements ProducerContract
        {
            /** @var list<string> */
            public array $calls = [];

            public function produce(ProducerMessage $message, ?MessageSerializer $serializer = null): void
            {
                $this->calls[] = 'produce';
            }

            public function produceSync(ProducerMessage $message, ?MessageSerializer $serializer = null): void
            {
                $this->calls[] = 'produceSync';
            }

            public function flush(): void
            {
                $this->calls[] = 'flush';
            }

            public function hasFatalError(): bool
            {
                return false;
            }

            public function beginTransaction(?int $timeoutInMilliseconds = null): void
            {
                $this->calls[] = 'begin';
            }

            public function abortTransaction(?int $timeoutInMilliseconds = null): void
            {
                $this->calls[] = 'abort';
            }

            public function commitTransaction(?int $timeoutInMilliseconds = null): void
            {
                $this->calls[] = 'commit';
            }
        };

        config(['kafka.connections.default.producer.options' => ['transactional.id' => 'app']]);

        $this->app->bind(Producer::class, fn () => $producer);

        Kafka::transaction(function () {
            Kafka::publish('orders')->withBody(['id' => 1])->send();
            Kafka::publishSync('orders')->withBody(['id' => 2])->send();
        });
        Kafka::flush();

        $this->assertSame(['begin', 'produce', 'produceSync', 'commit', 'flush'], $producer->calls);
        $this->assertSame($producer, Kafka::connection()->producer(), 'The producer is kept, as it never reports a fatal error.');

        try {
            Kafka::transaction(fn () => throw new RuntimeException('Failed'));
        } catch (RuntimeException) {
            $this->assertSame('abort', $producer->calls[array_key_last($producer->calls)]);
        }
        $this->assertSame(0, Kafka::connection()->producedMessages());
        $this->assertSame([], Kafka::connection()->pullFailedDeliveries());
    }
}
