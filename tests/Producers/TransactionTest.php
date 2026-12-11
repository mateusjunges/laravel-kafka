<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Producers;

use Closure;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use InvalidArgumentException;
use Junges\Kafka\Config\Config;
use Junges\Kafka\Config\ConnectionConfig;
use Junges\Kafka\Connection;
use Junges\Kafka\Events\PublishingMessage;
use Junges\Kafka\Exceptions\Transactions\TransactionFatalErrorException;
use Junges\Kafka\Exceptions\Transactions\TransactionRequired;
use Junges\Kafka\Exceptions\Transactions\TransactionShouldBeAbortedException;
use Junges\Kafka\Exceptions\Transactions\TransactionShouldBeRetriedException;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Message\Serializers\JsonSerializer;
use Junges\Kafka\Producers\Producer;
use Junges\Kafka\Tests\LaravelKafkaTestCase;
use LogicException;
use Mockery as m;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RdKafka\Exception as RdKafkaException;
use RdKafka\KafkaErrorException;
use RdKafka\Producer as KafkaProducer;
use RdKafka\ProducerTopic;
use RuntimeException;
use Throwable;
use WeakReference;

final class TransactionTest extends LaravelKafkaTestCase
{
    public static function fatalErrorSteps(): array
    {
        return [
            'beginning the transaction' => ['begin', TransactionFatalErrorException::class],
            'publishing in the callback' => ['publish', RdKafkaException::class],
            'committing the transaction' => ['commit', TransactionFatalErrorException::class],
            'aborting the transaction' => ['abort', RuntimeException::class],
        ];
    }

    #[Test]
    public function it_commits_the_transaction_and_returns_the_result_of_the_callback(): void
    {
        $producer = $this->mockTransactionalProducer();
        $producer->shouldReceive('beginTransaction')->once()->globally()->ordered();
        $producer->shouldReceive('produce')->twice()->globally()->ordered();
        $producer->shouldReceive('commitTransaction')->once()->globally()->ordered();
        $producer->shouldNotReceive('abortTransaction');

        $result = Kafka::connection()->transaction(function (Connection $connection) {
            $connection->publish('ledger')->withBody(['amount' => 10])->send();
            $connection->publish('notifications')->withBody(['sent' => true])->send();

            return 'done';
        });

        $this->assertSame('done', $result);
    }

    #[Test]
    public function the_facade_runs_the_transaction_on_the_default_connection(): void
    {
        $producer = $this->mockTransactionalProducer();
        $producer->shouldReceive('beginTransaction')->once();
        $producer->shouldReceive('commitTransaction')->once();

        $calls = 0;

        $result = Kafka::transaction(function (Connection $connection) use (&$calls) {
            $calls++;
            $this->assertSame(Kafka::connection(), $connection);

            return 'done';
        }, attempts: 1);

        $this->assertSame('done', $result);
        $this->assertSame(1, $calls);
    }

    #[Test]
    public function it_aborts_the_transaction_when_the_callback_throws(): void
    {
        $producer = $this->mockTransactionalProducer();
        $producer->shouldReceive('beginTransaction')->once();
        $producer->shouldNotReceive('commitTransaction');
        $producer->shouldReceive('abortTransaction')->once();

        $this->expectExceptionObject($exception = new RuntimeException('Failed'));

        Kafka::connection()->transaction(fn () => throw $exception);
    }

    #[Test]
    public function it_retries_committing_the_transaction_when_the_error_is_retriable(): void
    {
        $producer = $this->mockTransactionalProducer();
        $producer->shouldReceive('beginTransaction')->once();
        $producer->shouldReceive('commitTransaction')->times(3)->andReturnUsing($this->failing(2, fn () => $this->retriable()));
        $producer->shouldNotReceive('abortTransaction');

        $calls = 0;

        Kafka::connection()->transaction(function () use (&$calls) {
            $calls++;
        });

        $this->assertSame(1, $calls);
    }

    #[Test]
    public function it_retries_beginning_the_transaction_when_the_error_is_retriable(): void
    {
        $producer = $this->mockTransactionalProducer();
        $producer->shouldReceive('beginTransaction')->times(3)->andReturnUsing($this->failing(2, fn () => $this->retriable()));
        $producer->shouldReceive('commitTransaction')->once();
        $producer->shouldNotReceive('abortTransaction');

        $calls = 0;

        Kafka::connection()->transaction(function () use (&$calls) {
            $calls++;
        });

        $this->assertSame(1, $calls);
    }

    #[Test]
    public function it_gives_up_beginning_the_transaction_after_the_given_attempts(): void
    {
        $producer = $this->mockTransactionalProducer();
        $producer->shouldReceive('beginTransaction')->twice()->andThrow($this->retriable());
        $producer->shouldNotReceive('commitTransaction');
        $producer->shouldNotReceive('abortTransaction');

        $calls = 0;

        try {
            Kafka::connection()->transaction(function () use (&$calls) {
                $calls++;
            }, attempts: 2);

            $this->fail('Beginning the transaction failed on every attempt, so an exception should be thrown.');
        } catch (TransactionShouldBeRetriedException) {
            $this->assertSame(0, $calls);
        }
    }

    #[Test]
    public function it_runs_the_callback_again_when_the_transaction_must_be_aborted(): void
    {
        $producer = $this->mockTransactionalProducer();
        $producer->shouldReceive('beginTransaction')->twice();
        $producer->shouldReceive('commitTransaction')->twice()->andReturnUsing($this->failing(1, fn () => $this->abortRequired()));
        $producer->shouldReceive('abortTransaction')->once();

        $calls = 0;

        Kafka::connection()->transaction(function () use (&$calls) {
            $calls++;
        });

        $this->assertSame(2, $calls);
    }

    #[Test]
    public function it_gives_up_when_the_transaction_must_be_aborted_on_every_attempt(): void
    {
        $producer = $this->mockTransactionalProducer();
        $producer->shouldReceive('beginTransaction')->twice();
        $producer->shouldReceive('commitTransaction')->twice()->andThrow($this->abortRequired());
        $producer->shouldReceive('abortTransaction')->twice();

        $this->expectException(TransactionShouldBeAbortedException::class);

        Kafka::connection()->transaction(fn () => null, attempts: 2);
    }

    #[Test]
    #[DataProvider('fatalErrorSteps')]
    public function it_replaces_the_producer_after_a_fatal_error(string $failingStep, string $expectedException): void
    {
        config(['kafka.connections.default.producer.options' => ['transactional.id' => 'app']]);

        $fatal = fn () => throw new KafkaErrorException('Fenced', RD_KAFKA_RESP_ERR__FENCED, 'fenced', true, false, false);

        $topic = m::mock(ProducerTopic::class);
        $topic->shouldReceive('producev')->andReturnUsing(
            $failingStep === 'publish' ? fn () => throw new RdKafkaException('Local: Fatal error', RD_KAFKA_RESP_ERR__FATAL) : fn () => null
        );

        $fencedKafka = $this->mockTransactionalKafka($topic);
        $fencedKafka->shouldReceive('initTransactions')->andReturnUsing($failingStep === 'begin' ? $fatal : fn () => null);
        $fencedKafka->shouldReceive('commitTransaction')->andReturnUsing($fatal);
        $fencedKafka->shouldReceive('abortTransaction')->times($failingStep === 'abort' ? 1 : 0)->andReturnUsing($fatal);

        $newKafka = $this->mockTransactionalKafka(m::mock(ProducerTopic::class, ['producev' => null]));
        $newKafka->shouldReceive('initTransactions')->once();
        $newKafka->shouldReceive('commitTransaction')->once();

        $instances = [$fencedKafka, $newKafka];
        $this->app->bind(KafkaProducer::class, function () use (&$instances) {
            return array_shift($instances);
        });

        $connection = Kafka::connection();

        try {
            $connection->transaction(function (Connection $connection) use ($failingStep) {
                $connection->publish('ledger')->withBody(['amount' => 10])->send();

                if ($failingStep === 'abort') {
                    throw new RuntimeException('The callback failed.');
                }
            });

            $this->fail('The transaction did not fail.');
        } catch (Throwable $exception) {
            $this->assertInstanceOf($expectedException, $exception);
        }

        $this->assertTrue($connection->producer()->hasFatalError() === false, 'The connection replaced its producer.');

        $this->assertSame('done', $connection->transaction(function (Connection $connection) {
            $connection->publish('ledger')->withBody(['amount' => 20])->send();

            return 'done';
        }));
    }

    #[Test]
    public function it_keeps_the_producer_after_an_error_that_is_not_fatal(): void
    {
        config(['kafka.connections.default.producer.options' => ['transactional.id' => 'app']]);

        $kafka = $this->mockTransactionalKafka(m::mock(ProducerTopic::class));
        $kafka->shouldReceive('initTransactions')->once();
        $kafka->shouldReceive('commitTransaction')->andThrow(new KafkaErrorException('Invalid state', RD_KAFKA_RESP_ERR__STATE, 'state', false, false, false));
        $kafka->shouldReceive('abortTransaction')->once();
        $this->app->bind(KafkaProducer::class, fn () => $kafka);

        $connection = Kafka::connection();
        $producer = $connection->producer();

        try {
            $connection->transaction(fn () => null);
            $this->fail('The transaction did not fail.');
        } catch (KafkaErrorException $exception) {
            $this->assertSame(RD_KAFKA_RESP_ERR__STATE, $exception->getCode());
        }

        $this->assertSame($producer, $connection->producer());
    }

    #[Test]
    public function it_does_not_allow_nested_transactions(): void
    {
        $producer = $this->mockTransactionalProducer();
        $producer->shouldReceive('beginTransaction')->once();
        $producer->shouldReceive('abortTransaction')->once();
        $producer->shouldNotReceive('commitTransaction');

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A transaction is already running on the [default] Kafka connection.');

        Kafka::connection()->transaction(fn (Connection $connection) => $connection->transaction(fn () => null));
    }

    #[Test]
    public function a_producer_is_freed_once_nothing_uses_it(): void
    {
        $producer = $this->app->make(Producer::class, [
            'config' => new Config(broker: 'localhost:9092', topics: []),
            'serializer' => new JsonSerializer,
        ]);

        $reference = WeakReference::create($producer);
        unset($producer);

        $this->assertNull($reference->get(), 'The librdkafka callbacks keep the producer alive.');
    }

    #[Test]
    public function transactions_wait_30_seconds_for_kafka_by_default(): void
    {
        config(['kafka.connections.default.producer.options' => ['transactional.id' => 'app']]);

        $kafka = $this->mockTransactionalKafka(m::mock(ProducerTopic::class));
        $kafka->shouldReceive('initTransactions')->once()->with(30000);
        $kafka->shouldReceive('commitTransaction')->once()->with(30000);
        $kafka->shouldReceive('abortTransaction')->once()->with(30000);
        $this->app->bind(KafkaProducer::class, fn () => $kafka);

        Kafka::connection()->transaction(fn () => null);

        try {
            Kafka::connection()->transaction(fn () => throw new RuntimeException('The callback failed.'));
        } catch (RuntimeException) {
        }
    }

    #[Test]
    public function the_transaction_timeout_can_be_configured_and_overridden(): void
    {
        config(['kafka.connections.default.producer' => [
            'transaction_timeout_ms' => 45000,
            'options' => ['transactional.id' => 'app'],
        ]]);

        $kafka = $this->mockTransactionalKafka(m::mock(ProducerTopic::class));
        $kafka->shouldReceive('initTransactions')->once()->with(45000);
        $kafka->shouldReceive('commitTransaction')->once()->with(45000);
        $kafka->shouldReceive('commitTransaction')->once()->with(6000);
        $kafka->shouldReceive('abortTransaction')->once()->with(5000);
        $this->app->bind(KafkaProducer::class, fn () => $kafka);

        Kafka::connection()->transaction(fn () => null);

        $producer = Kafka::connection()->producer();
        $producer->beginTransaction();
        $producer->abortTransaction(5000);
        $producer->beginTransaction();
        $producer->commitTransaction(6000);
    }

    #[Test]
    public function the_producer_is_replaced_when_the_commit_times_out_on_every_attempt(): void
    {
        config(['kafka.connections.default.producer.options' => ['transactional.id' => 'app']]);

        $timedOut = new KafkaErrorException('Timed out', RD_KAFKA_RESP_ERR__TIMED_OUT, 'timed out', false, true, false);

        $stuckKafka = $this->mockTransactionalKafka(m::mock(ProducerTopic::class));
        $stuckKafka->shouldReceive('initTransactions')->once();
        $stuckKafka->shouldReceive('commitTransaction')->times(3)->andThrow($timedOut);
        $stuckKafka->shouldNotReceive('abortTransaction');

        $newKafka = $this->mockTransactionalKafka(m::mock(ProducerTopic::class));
        $newKafka->shouldReceive('initTransactions')->once();
        $newKafka->shouldReceive('commitTransaction')->once();

        $instances = [$stuckKafka, $newKafka];
        $this->app->bind(KafkaProducer::class, function () use (&$instances) {
            return array_shift($instances);
        });

        try {
            Kafka::connection()->transaction(fn () => null);
            $this->fail('The commit did not time out.');
        } catch (TransactionShouldBeRetriedException) {
        }

        $this->assertSame('done', Kafka::connection()->transaction(fn () => 'done'));
    }

    #[Test]
    public function the_producer_is_replaced_when_the_abort_times_out_on_every_attempt(): void
    {
        config(['kafka.connections.default.producer.options' => ['transactional.id' => 'app']]);

        $timedOut = new KafkaErrorException('Timed out', RD_KAFKA_RESP_ERR__TIMED_OUT, 'timed out', false, true, false);

        $stuckKafka = $this->mockTransactionalKafka(m::mock(ProducerTopic::class));
        $stuckKafka->shouldReceive('initTransactions')->once();
        $stuckKafka->shouldReceive('abortTransaction')->times(3)->andThrow($timedOut);

        $newKafka = $this->mockTransactionalKafka(m::mock(ProducerTopic::class));
        $newKafka->shouldReceive('initTransactions')->once();
        $newKafka->shouldReceive('commitTransaction')->once();

        $instances = [$stuckKafka, $newKafka];
        $this->app->bind(KafkaProducer::class, function () use (&$instances) {
            return array_shift($instances);
        });

        Exceptions::fake();

        try {
            Kafka::connection()->transaction(fn () => throw new RuntimeException('The callback failed.'));
        } catch (RuntimeException) {
        }

        Exceptions::assertReported(TransactionShouldBeRetriedException::class);
        $this->assertSame('done', Kafka::connection()->transaction(fn () => 'done'));
    }

    #[Test]
    #[TestWith([0])]
    #[TestWith([-1])]
    public function the_transaction_timeout_must_be_at_least_one_millisecond(int $timeout): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("The transaction timeout of the Kafka connection [default] must be at least 1 millisecond, [{$timeout}] given.");

        ConnectionConfig::fromArray('default', ['brokers' => 'broker', 'producer' => ['transaction_timeout_ms' => $timeout]]);
    }

    #[Test]
    public function an_empty_transaction_timeout_uses_the_default(): void
    {
        $this->assertSame(30000, ConnectionConfig::fromArray('default', ['brokers' => 'broker', 'producer' => ['transaction_timeout_ms' => '']])->transactionTimeoutInMs);
        $this->assertSame(45000, ConnectionConfig::fromArray('default', ['brokers' => 'broker', 'producer' => ['transaction_timeout_ms' => '45000']])->transactionTimeoutInMs);
    }

    #[Test]
    public function it_requires_a_transactional_id(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Transactions require a [transactional.id] in the producer options of the [default] Kafka connection.');

        Kafka::connection()->transaction(fn () => null);
    }

    #[Test]
    public function messages_of_a_transactional_connection_can_only_be_published_inside_a_transaction(): void
    {
        config(['kafka.connections.default.producer.options' => ['transactional.id' => 'app']]);

        Event::fake([PublishingMessage::class]);

        $topic = m::mock(ProducerTopic::class);
        $topic->shouldReceive('producev')->twice();

        $kafka = $this->mockTransactionalKafka($topic);
        $kafka->shouldReceive('initTransactions')->once();
        $kafka->shouldReceive('commitTransaction')->once();
        $kafka->shouldReceive('abortTransaction')->once();
        $this->app->bind(KafkaProducer::class, fn () => $kafka);

        $connection = Kafka::connection();
        $publish = fn () => $connection->publish('ledger')->withBody(['amount' => 10])->send();

        $this->assertRequiresTransaction($publish, 'before the first transaction');
        $this->assertRequiresTransaction(fn () => $connection->publishSync('ledger')->withBody(['amount' => 10])->send(), 'synchronously');
        Event::assertNotDispatched(PublishingMessage::class);

        $connection->transaction($publish);
        $this->assertRequiresTransaction($publish, 'after a committed transaction');

        try {
            $connection->transaction(function () use ($publish) {
                $publish();

                throw new RuntimeException('The callback failed.');
            });
        } catch (RuntimeException) {
        }

        $this->assertRequiresTransaction($publish, 'after an aborted transaction');
    }

    #[Test]
    public function a_transactional_id_in_the_connection_options_also_requires_a_transaction(): void
    {
        config(['kafka.connections.default.options' => ['transactional.id' => 'app']]);

        $this->app->bind(KafkaProducer::class, fn () => $this->mockTransactionalKafka(m::mock(ProducerTopic::class)));

        $this->assertRequiresTransaction(fn () => Kafka::connection()->publish('ledger')->withBody(['amount' => 10])->send(), 'with the id in the connection options');
    }

    #[Test]
    #[TestWith([null])]
    #[TestWith([''])]
    public function an_empty_transactional_id_does_not_make_the_connection_transactional(?string $transactionalId): void
    {
        config(['kafka.connections.default.producer.options' => ['transactional.id' => $transactionalId]]);

        $topic = m::mock(ProducerTopic::class);
        $topic->shouldReceive('producev')->once();
        $this->app->bind(KafkaProducer::class, fn () => $this->mockTransactionalKafka($topic));

        Kafka::connection()->publish('ledger')->withBody(['amount' => 10])->send();

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Transactions require a [transactional.id]');

        Kafka::connection()->transaction(fn () => null);
    }

    #[Test]
    public function messages_can_not_be_published_once_the_transaction_is_being_aborted_even_if_the_abort_fails(): void
    {
        config(['kafka.connections.default.producer.options' => ['transactional.id' => 'app']]);

        $kafka = $this->mockTransactionalKafka(m::mock(ProducerTopic::class));
        $kafka->shouldReceive('initTransactions')->once();
        $kafka->shouldReceive('abortTransaction')->once()->andThrow(new KafkaErrorException('Timed out', RD_KAFKA_RESP_ERR__TIMED_OUT, 'timed out', false, true, false));
        $this->app->bind(KafkaProducer::class, fn () => $kafka);

        $producer = Kafka::connection()->producer();
        $producer->beginTransaction();

        try {
            $producer->abortTransaction();
            $this->fail('The abort did not fail.');
        } catch (TransactionShouldBeRetriedException) {
        }

        $this->assertRequiresTransaction(fn () => Kafka::connection()->publish('ledger')->withBody(['amount' => 10])->send(), 'after a failed abort');
    }

    #[Test]
    public function retriable_abort_errors_are_retried(): void
    {
        $producer = $this->mockTransactionalProducer();
        $producer->shouldReceive('beginTransaction')->once();
        $producer->shouldReceive('abortTransaction')->twice()->andReturnUsing($this->failing(1, fn () => $this->retriable()));
        Exceptions::fake();

        try {
            Kafka::connection()->transaction(fn () => throw new RuntimeException('The callback failed.'));
        } catch (RuntimeException) {
        }

        Exceptions::assertNothingReported();
    }

    #[Test]
    public function faked_transactional_connections_only_publish_inside_a_transaction(): void
    {
        config(['kafka.connections.default.producer.options' => ['transactional.id' => 'app']]);

        Kafka::fake();

        $this->assertRequiresTransaction(fn () => Kafka::connection()->publish('ledger')->withBody(['amount' => 10])->send(), 'with the fake');

        Kafka::assertNothingPublished();
    }

    #[Test]
    public function transactions_can_be_used_with_the_kafka_fake(): void
    {
        config(['kafka.connections.default.producer.options' => ['transactional.id' => 'app']]);

        Kafka::fake();

        Kafka::connection()->transaction(function (Connection $connection) {
            $connection->publish('ledger')->withBody(['amount' => 10])->send();
        });

        Kafka::assertPublishedOn('ledger');
    }

    private function mockTransactionalProducer(): MockInterface
    {
        config(['kafka.connections.default.producer.options' => ['transactional.id' => 'app']]);

        $producer = m::mock(Producer::class);
        $producer->shouldReceive('flush')->byDefault();
        $producer->shouldReceive('hasFatalError')->andReturnFalse()->byDefault();

        $this->app->bind(Producer::class, fn () => $producer);

        return $producer;
    }

    private function mockTransactionalKafka(ProducerTopic $topic): MockInterface
    {
        $kafka = m::mock(KafkaProducer::class);
        $kafka->shouldReceive('newTopic')->andReturn($topic);
        $kafka->shouldReceive('poll');
        $kafka->shouldReceive('flush')->andReturn(RD_KAFKA_RESP_ERR_NO_ERROR);
        $kafka->shouldReceive('beginTransaction');

        return $kafka;
    }

    private function assertRequiresTransaction(Closure $publish, string $when): void
    {
        try {
            $publish();
            $this->fail("A message was published outside a transaction {$when}.");
        } catch (TransactionRequired $exception) {
            $this->assertInstanceOf(LogicException::class, $exception);
            $this->assertStringContainsString('The [default] Kafka connection has a [transactional.id]', $exception->getMessage());
        }
    }

    /** Throw the exception the given number of times, and then succeed. */
    private function failing(int $times, callable $exception): callable
    {
        return function () use (&$times, $exception) {
            if ($times-- > 0) {
                throw $exception();
            }
        };
    }

    private function retriable(): TransactionShouldBeRetriedException
    {
        return TransactionShouldBeRetriedException::new(new KafkaErrorException('Timed out', 1, 'timed out', false, true, false));
    }

    private function abortRequired(): TransactionShouldBeAbortedException
    {
        return TransactionShouldBeAbortedException::new(new KafkaErrorException('Abort', 1, 'abort', false, false, true));
    }
}
