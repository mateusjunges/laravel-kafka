<?php declare(strict_types=1);

namespace Junges\Kafka\Tests;

use InvalidArgumentException;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Message\ConsumedMessage;
use Junges\Kafka\Tests\Fakes\FakeKafkaConsumer;
use Junges\Kafka\Tests\Fakes\FakeMiddleware;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;

final class ConsumerMiddlewareTest extends LaravelKafkaTestCase
{
    #[Test]
    public function it_adds_global_middlewares_to_every_consumer(): void
    {
        $global = fn (ConsumerMessage $message, callable $next) => $next($message);

        Kafka::consumerMiddleware([$global, FakeMiddleware::class]);

        $this->assertSame([$global, FakeMiddleware::class], $this->getPropertyWithReflection('middlewares', Kafka::consumer(['orders'])));

        config(['kafka.connections.analytics' => ['brokers' => 'analytics:9092']]);

        $this->assertSame([$global, FakeMiddleware::class], $this->getPropertyWithReflection('middlewares', Kafka::connection('analytics')->consumer()));
    }

    #[Test]
    public function consumers_accept_one_middleware_or_a_list_like_the_global_ones(): void
    {
        FakeMiddleware::$messages = [];
        $calls = [];

        Kafka::fake();
        Kafka::shouldReceiveMessages([new ConsumedMessage('orders', 0, [], ['id' => 1], null, 0, null)]);

        Kafka::consumer(['orders'])
            ->withMiddleware(['first' => function (ConsumerMessage $message, callable $next) use (&$calls) {
                $calls[] = 'first';

                return $next($message);
            }, FakeMiddleware::class])
            ->withMiddleware(function (ConsumerMessage $message, callable $next) use (&$calls) {
                $calls[] = 'last';

                return $next($message);
            })
            ->withHandler(function () use (&$calls) {
                $calls[] = 'handler';
            })
            ->build()
            ->consume();

        $this->assertSame(['first', 'last', 'handler'], $calls);
        $this->assertCount(1, FakeMiddleware::$messages);
    }

    #[Test]
    #[TestWith(['consumer'])]
    #[TestWith(['global'])]
    public function an_array_callable_is_rejected_as_a_list_when_it_is_registered(string $where): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('[string] given. Give a method with the first class callable syntax');

        $arrayCallable = [new FakeMiddleware(config()), '__invoke'];

        $where === 'consumer' ? Kafka::consumer()->withMiddleware($arrayCallable) : Kafka::consumerMiddleware($arrayCallable);
    }

    #[Test]
    public function it_applies_middlewares_registered_after_the_connection_is_resolved(): void
    {
        Kafka::connection();

        Kafka::consumerMiddleware(FakeMiddleware::class);

        $this->assertSame([FakeMiddleware::class], $this->getPropertyWithReflection('middlewares', Kafka::consumer()));
    }

    #[Test]
    public function global_middlewares_run_before_the_middlewares_of_each_consumer(): void
    {
        $calls = [];

        Kafka::consumerMiddleware(function (ConsumerMessage $message, callable $next) use (&$calls) {
            $calls[] = 'global';

            return $next($message);
        });

        Kafka::fake();
        Kafka::shouldReceiveMessages([new ConsumedMessage('orders', 0, [], ['id' => 1], null, 0, null)]);

        Kafka::consumer(['orders'])
            ->withMiddleware(function (ConsumerMessage $message, callable $next) use (&$calls) {
                $calls[] = 'consumer';

                return $next($message);
            })
            ->withHandler(function () use (&$calls) {
                $calls[] = 'handler';
            })
            ->build()
            ->consume();

        $this->assertSame(['global', 'consumer', 'handler'], $calls);
    }

    #[Test]
    public function the_kafka_fake_keeps_the_global_middlewares(): void
    {
        FakeMiddleware::$messages = [];

        Kafka::consumerMiddleware(FakeMiddleware::class);

        Kafka::fake();
        Kafka::shouldReceiveMessages([new ConsumedMessage('orders', 0, [], ['id' => 1], null, 0, null)]);

        $consumer = new FakeKafkaConsumer;

        Kafka::consumerFor($consumer)->build()->consume();

        $this->assertCount(1, FakeMiddleware::$messages);
        $this->assertCount(1, $consumer->handled);
    }
}
