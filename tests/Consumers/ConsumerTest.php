<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Consumers;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Sleep;
use Junges\Kafka\Commit\VoidCommitter;
use Junges\Kafka\Config\Config;
use Junges\Kafka\Consumers\Consumer;
use Junges\Kafka\Consumers\DeadLetterHeaders;
use Junges\Kafka\Consumers\MessageHandler;
use Junges\Kafka\Contracts\Committer;
use Junges\Kafka\Contracts\CommitterFactory;
use Junges\Kafka\Contracts\Consumer as ConsumerContract;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Contracts\Handler;
use Junges\Kafka\Events\MessageConsumed;
use Junges\Kafka\Events\MessageSentToDlq;
use Junges\Kafka\Events\MessageSkipped;
use Junges\Kafka\Exceptions\ConsumerException;
use Junges\Kafka\Exceptions\ContextAwareException;
use Junges\Kafka\Exceptions\CouldNotPublishMessage;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Message\ConsumedMessage;
use Junges\Kafka\Message\Deserializers\JsonDeserializer;
use Junges\Kafka\Tests\Fakes\FakeConsumer;
use Junges\Kafka\Tests\Fakes\FakeHandler;
use Junges\Kafka\Tests\LaravelKafkaTestCase;
use LogicException;
use Mockery as m;
use PHPUnit\Framework\Attributes\Test;
use RdKafka\Exception as RdKafkaException;
use RdKafka\KafkaConsumer;
use RdKafka\KafkaConsumerTopic;
use RdKafka\Message;
use RdKafka\Producer as KafkaProducer;
use RdKafka\ProducerTopic;
use RdKafka\TopicPartition;
use ReflectionMethod;
use RuntimeException;
use Throwable;

final class ConsumerTest extends LaravelKafkaTestCase
{
    /** The handler of the config created by configForFailingHandler(). */
    private object $failingHandler;

    private ?ConsumerContract $stoppableConsumer = null;

    private bool $stoppableConsumerStopped = false;

    private string $stoppedConsumerMessage = '';

    private int $countBeforeConsuming = 0;

    private int $countAfterConsuming = 0;

    #[Test]
    public function it_consumes_a_message_successfully_and_commit(): void
    {
        $fakeHandler = new FakeHandler;

        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test-topic';
        $message->payload = '{"body": "message payload"}';
        $message->offset = 0;
        $message->partition = 1;
        $message->headers = [];

        $this->mockConsumerWithMessage($message);

        $this->mockProducer();

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: new MessageHandler($fakeHandler),
            sasl: null,
            dlq: null,
            maxMessages: 1,
        );

        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        $this->assertInstanceOf(ConsumedMessage::class, $fakeHandler->lastMessage());
    }

    #[Test]
    public function it_can_consume_messages(): void
    {
        Event::fake();

        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test';
        $message->payload = '{"body": "message payload"}';
        $message->headers = [];
        $message->partition = 1;
        $message->offset = 0;

        $this->mockConsumerWithMessage($message);

        $this->mockProducer();

        $consumer = Kafka::consumer(['test'])
            ->withHandler($fakeConsumer = new FakeConsumer)
            ->withAutoCommit()
            ->stopAfterMessages(1)
            ->build();

        $consumer->consume();
        $this->assertInstanceOf(ConsumedMessage::class, $fakeConsumer->getMessage());
        Event::assertDispatched(MessageConsumed::class, fn (MessageConsumed $e) => $e->message === $fakeConsumer->getMessage());
    }

    #[Test]
    public function it_counts_the_message_limit_again_on_each_call_to_consume(): void
    {
        $messages = array_map(function (int $offset) {
            $message = new Message;
            $message->err = 0;
            $message->topic_name = 'test';
            $message->payload = '{"body": "message payload"}';
            $message->headers = [];
            $message->partition = 0;
            $message->offset = $offset;

            return $message;
        }, [0, 1, 2]);

        $this->mockConsumerWithMessage(...$messages);
        $this->mockProducer();

        $handled = [];

        $consumer = Kafka::consumer(['test'])
            ->withHandler(function (ConsumerMessage $message) use (&$handled) {
                $handled[] = $message->getOffset();
            })
            ->stopAfterMessages(1)
            ->build();

        $consumer->consume();
        $consumer->consume();

        $this->assertSame([0, 1], $handled);
        $this->assertSame(1, $consumer->consumedMessagesCount());
    }

    #[Test]
    public function consume_message_with_error(): void
    {
        $this->mockProducer();

        $this->expectException(ConsumerException::class);

        $fakeHandler = new FakeHandler;

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: new MessageHandler($fakeHandler),
            sasl: null,
            dlq: null,
            maxMessages: 1,
        );

        $message = new Message;
        $message->err = 1;
        $message->topic_name = 'test-topic';

        $this->mockConsumerWithMessageFailingCommit($message);

        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();
    }

    #[Test]
    public function can_stop_consume(): void
    {
        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test';
        $message->payload = '{"body": "message payload"}';
        $message->offset = 0;
        $message->partition = 1;
        $message->headers = [];

        $message2 = new Message;
        $message2->err = 0;
        $message2->key = 'key2';
        $message2->topic_name = 'test2';
        $message2->payload = '{"body": "message payload2"}';
        $message2->offset = 0;
        $message2->partition = 1;
        $message2->headers = [];

        $this->mockConsumerWithMessage($message, $message2);

        $this->mockProducer();

        $this->stoppableConsumer = Kafka::consumer(['test'])
            ->onStopConsuming(function () {
                $this->stoppableConsumerStopped = true;
                $this->stoppedConsumerMessage = 'Consumer stopped.';
            })
            ->withHandler(function (ConsumerMessage $message, ConsumerContract $consumer) {
                if ($message->getKey() === 'key2') {
                    $consumer->stopConsuming();
                }
            })
            ->withAutoCommit()
            ->build();

        $this->stoppableConsumer->consume();

        $this->assertSame(2, $this->stoppableConsumer->consumedMessagesCount());
        $this->assertTrue($this->stoppableConsumerStopped);
        $this->assertSame('Consumer stopped.', $this->stoppedConsumerMessage);
    }

    #[Test]
    public function it_accepts_custom_committer(): void
    {
        $fakeHandler = new FakeHandler;

        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test-topic';
        $message->payload = '{"body": "message payload"}';
        $message->offset = 0;
        $message->partition = 1;
        $message->headers = [];

        $this->mockConsumerWithMessage($message);

        $this->mockProducer();

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: new MessageHandler($fakeHandler),
            sasl: null,
            dlq: null,
            maxMessages: 1,
        );

        $mockedCommitterFactory = $this->createMock(CommitterFactory::class);
        $mockedCommitterFactory->expects($this->once())
            ->method('make')
            ->willReturn(new VoidCommitter);

        $consumer = new Consumer($config, new JsonDeserializer, $mockedCommitterFactory);
        $consumer->consume();

        $this->assertInstanceOf(ConsumedMessage::class, $fakeHandler->lastMessage());

        $committer = $this->getPropertyWithReflection('committer', $consumer);
        $this->assertInstanceOf(VoidCommitter::class, $committer);
    }

    #[Test]
    public function can_consume_tombstone_messages(): void
    {
        $fakeHandler = new FakeHandler;

        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test-topic';
        $message->payload = null;
        $message->offset = 0;
        $message->partition = 1;
        $message->headers = [];

        $this->mockConsumerWithMessage($message);

        $this->mockProducer();

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: new MessageHandler($fakeHandler),
            sasl: null,
            dlq: null,
            maxMessages: 1,
        );

        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        $this->assertInstanceOf(ConsumedMessage::class, $fakeHandler->lastMessage());
    }

    #[Test]
    public function it_can_restart_consumer(): void
    {
        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test';
        $message->payload = '{"body": "message payload"}';
        $message->offset = 0;
        $message->partition = 1;
        $message->headers = [];

        $message2 = new Message;
        $message2->err = 0;
        $message2->key = 'key2';
        $message2->topic_name = 'test';
        $message2->payload = '{"body": "message payload2"}';
        $message2->offset = 0;
        $message2->partition = 1;
        $message2->headers = [];

        $this->mockConsumerWithMessage($message, $message2);
        $this->mockProducer();

        $fakeHandler = new MessageHandler(
            function (ConsumerMessage $message) {
                // sleep 100 milliseconds to simulate restart interval check
                usleep(100 * 1000);
                $this->artisan('kafka:restart');
            },
            []
        );

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: $fakeHandler,
            sasl: null,
            dlq: null,
            maxMessages: 2,
            restartInterval : 100
        );

        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        // finally only one message should be consumed
        $this->assertEquals(1, $consumer->consumedMessagesCount());
    }

    #[Test]
    public function can_stop_consume_if_max_time_reached()
    {
        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test';
        $message->payload = '{"body": "message payload"}';
        $message->offset = 0;
        $message->partition = 1;
        $message->headers = [];

        $message2 = new Message;
        $message2->err = 0;
        $message2->key = 'key2';
        $message2->topic_name = 'test2';
        $message2->payload = '{"body": "message payload2"}';
        $message2->offset = 0;
        $message2->partition = 1;
        $message2->headers = [];

        $this->mockConsumerWithMessage($message, $message2);
        $this->mockProducer();

        $fakeHandler = new MessageHandler(
            function (ConsumerMessage $message) {
                sleep(2);
            },
            []
        );

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: $fakeHandler,
            sasl: null,
            dlq: null,
            maxMessages: 2,
            maxTime: 1,
        );

        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        // finally only one message should be consumed
        $this->assertEquals(1, $consumer->consumedMessagesCount());
    }

    #[Test]
    public function it_run_callbacks_before_consume(): void
    {
        $fakeHandler = new FakeHandler;

        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test-topic';
        $message->payload = '{"body": "message payload"}';
        $message->offset = 0;
        $message->partition = 1;
        $message->headers = [];

        $this->mockConsumerWithMessage($message);

        $this->mockProducer();

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: new MessageHandler($fakeHandler),
            sasl: null,
            dlq: null,
            maxMessages: 1,
            beforeConsumingCallbacks: [
                fn () => $this->countBeforeConsuming = 1,
                fn () => $this->countBeforeConsuming++,
            ],
            afterConsumingCallbacks: [
                fn () => $this->countAfterConsuming = 1,
                fn () => $this->countAfterConsuming++,
            ]
        );

        $consumer = new Consumer($config, new JsonDeserializer);

        $consumer->consume();

        $this->assertInstanceOf(ConsumedMessage::class, $fakeHandler->lastMessage());
        $this->assertSame(2, $this->countBeforeConsuming);
        $this->assertSame(2, $this->countAfterConsuming);
    }

    #[Test]
    public function it_can_test_macroed_consumers(): void
    {
        $array = ['key' => false];
        Kafka::macro('macroedConsumer', function (string $topic) use (&$array) {
            return $this->consumer([$topic])->withHandler(function () use (&$array) {
                $array['key'] = true;
            });
        });

        Kafka::fake();
        Kafka::shouldReceiveMessages([
            new ConsumedMessage(
                topicName: 'change-key-to-true',
                partition: 0,
                headers: [],
                body: ['post_id' => 1],
                key: null,
                offset: 0,
                timestamp: 0
            ),
        ]);

        /** @var ConsumerContract $consumer */
        $consumer = Kafka::macroedConsumer('change-key-to-true')->build();
        $consumer->consume();

        $this->assertTrue($array['key']);
    }

    #[Test]
    public function it_provides_consumer_to_handler_classes(): void
    {
        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test-topic';
        $message->payload = '{"body": "message payload"}';
        $message->offset = 5;
        $message->partition = 1;
        $message->headers = [];

        $mockedKafkaConsumer = $this->mockKafkaConsumer()
            ->shouldReceive('subscribe')
            ->andReturn(m::self())
            ->shouldReceive('consume')
            ->withAnyArgs()
            ->andReturn($message)
            ->getMock();

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);
        $this->mockProducer();

        $handlerCalled = false;
        $consumerProvided = false;
        $messageData = null;

        $handler = new class($handlerCalled, $consumerProvided, $messageData) implements Handler
        {
            public function __construct(
                private bool &$handlerCalledRef,
                private bool &$consumerProvidedRef,
                private mixed &$messageDataRef
            ) {}

            public function __invoke(ConsumerMessage $message, ConsumerContract $consumer): void
            {
                $this->handlerCalledRef = true;
                $this->consumerProvidedRef = $consumer !== null;
                $this->messageDataRef = [
                    'topic' => $message->getTopicName(),
                    'partition' => $message->getPartition(),
                    'offset' => $message->getOffset(),
                    'has_consumer' => $consumer !== null,
                    'can_commit' => method_exists($consumer, 'commit'),
                ];
            }
        };

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: new MessageHandler($handler, []),
            maxMessages: 1,
            autoCommit: false
        );

        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        $this->assertTrue($handlerCalled);
        $this->assertTrue($consumerProvided);
        $this->assertEquals('test-topic', $messageData['topic']);
        $this->assertEquals(1, $messageData['partition']);
        $this->assertEquals(5, $messageData['offset']);
        $this->assertTrue($messageData['has_consumer']);
        $this->assertTrue($messageData['can_commit']);
    }

    #[Test]
    public function it_allows_handler_classes_to_commit_manually(): void
    {
        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test-topic';
        $message->payload = '{"body": "message payload"}';
        $message->offset = 3;
        $message->partition = 2;
        $message->headers = [];

        $commitCalled = false;
        $commitParams = null;

        // Mock the committer to track manual commits
        $customCommitter = new class($commitCalled, $commitParams) implements Committer
        {
            public function __construct(private bool &$commitCalledRef, private mixed &$commitParamsRef) {}

            public function commit(ConsumerMessage|Message|array|null $messageOrOffsets = null): void
            {
                $this->commitCalledRef = true;
                $this->commitParamsRef = $messageOrOffsets;
            }

            public function commitAsync(ConsumerMessage|Message|array|null $messageOrOffsets = null): void
            {
                // Not used in this test
            }
        };

        $customCommitterFactory = new readonly class($customCommitter) implements CommitterFactory
        {
            public function __construct(private Committer $committer) {}

            public function make(KafkaConsumer $kafkaConsumer, Config $config): Committer
            {
                return $this->committer;
            }
        };

        $mockedKafkaConsumer = $this->mockKafkaConsumer()
            ->shouldReceive('subscribe')
            ->andReturn(m::self())
            ->shouldReceive('consume')
            ->withAnyArgs()
            ->andReturn($message)
            ->getMock();

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);
        $this->mockProducer();

        $handlerCalled = false;

        $handler = new class($handlerCalled) implements Handler
        {
            public function __construct(private bool &$handlerCalledRef) {}

            public function __invoke(ConsumerMessage $message, ConsumerContract $consumer): void
            {
                $this->handlerCalledRef = true;
                // Manually commit using the consumer parameter - just like closures!
                $consumer->commit($message);
            }
        };

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: new MessageHandler($handler, []),
            maxMessages: 1,
            autoCommit: false
        );

        $consumer = new Consumer($config, new JsonDeserializer, $customCommitterFactory);
        $consumer->consume();

        $this->assertTrue($handlerCalled);
        $this->assertTrue($commitCalled);
        $this->assertInstanceOf(ConsumerMessage::class, $commitParams);
        $this->assertEquals('test-topic', $commitParams->getTopicName());
        $this->assertEquals(2, $commitParams->getPartition());
        $this->assertEquals(3, $commitParams->getOffset());
    }

    #[Test]
    public function it_returns_empty_array_when_consumer_not_initialized(): void
    {
        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: new MessageHandler(new FakeHandler),
            sasl: null,
            dlq: null,
            maxMessages: 1,
        );

        $consumer = new Consumer($config, new JsonDeserializer);

        $partitions = $consumer->getAssignedPartitions();

        $this->assertIsArray($partitions);
        $this->assertEmpty($partitions);
    }

    #[Test]
    public function it_returns_assigned_partitions_when_consumer_initialized(): void
    {
        $fakeHandler = new FakeHandler;

        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test-topic';
        $message->payload = '{"body": "message payload"}';
        $message->offset = 0;
        $message->partition = 1;
        $message->headers = [];

        $expectedPartitions = [
            new TopicPartition('test-topic', 0),
            new TopicPartition('test-topic', 1),
        ];

        $this->mockConsumerWithMessageAndPartitions($message, $expectedPartitions);
        $this->mockProducer();

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: new MessageHandler($fakeHandler),
            sasl: null,
            dlq: null,
            maxMessages: 1,
            afterConsumingCallbacks: [function (ConsumerContract $consumer) use (&$partitions) {
                $partitions = $consumer->getAssignedPartitions();
            }],
        );

        $consumer = new Consumer($config, new JsonDeserializer);

        $consumer->consume();

        $this->assertIsArray($partitions);
        $this->assertCount(2, $partitions);
        $this->assertInstanceOf(TopicPartition::class, $partitions[0]);
        $this->assertInstanceOf(TopicPartition::class, $partitions[1]);

        // The consumer is closed once it stops consuming, so it has no partitions assigned anymore.
        $this->assertSame([], $consumer->getAssignedPartitions());
    }

    #[Test]
    public function it_sends_message_to_dlq_on_handler_exception(): void
    {
        Event::fake();

        $fakeHandler = new class implements Handler
        {
            public function __invoke(ConsumerMessage $message, ConsumerContract $consumer): void
            {
                throw new RuntimeException('fail');
            }
        };

        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test-topic';
        $message->payload = '{"body": "message payload"}';
        $message->partition = 1;
        $message->offset = 42;
        $message->timestamp = 1_700_000_000_000;
        $message->headers = ['laravel-kafka::message-id' => 'message-id'];

        Date::setTestNow(Date::createFromTimestampMs(1_800_000_000_123));

        $expectedHeaders = [
            'laravel-kafka::message-id' => 'message-id',
            DeadLetterHeaders::ORIGINAL_TOPIC => 'test-topic',
            DeadLetterHeaders::ORIGINAL_PARTITION => '1',
            DeadLetterHeaders::ORIGINAL_OFFSET => '42',
            DeadLetterHeaders::ORIGINAL_TIMESTAMP => '1700000000000',
            DeadLetterHeaders::CONSUMER_GROUP => 'group',
            DeadLetterHeaders::ATTEMPTS => '1',
            DeadLetterHeaders::FAILED_AT => '1800000000123',
            DeadLetterHeaders::EXCEPTION_CLASS => RuntimeException::class,
            DeadLetterHeaders::EXCEPTION_MESSAGE => 'fail',
            DeadLetterHeaders::EXCEPTION_CODE => '0',
        ];

        $this->mockConsumerWithMessage($message);
        $this->mockKafkaProducerForDlq($expectedHeaders);

        $config = new Config(
            broker: 'localhost:9092',
            topics: ['test-topic'],
            securityProtocol: null,
            groupId: 'group',
            handler: new MessageHandler($fakeHandler),
            sasl: null,
            dlq: 'dlq-topic',
            maxMessages: 1,
        );

        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        Event::assertDispatched(MessageSentToDlq::class, function (MessageSentToDlq $e) use ($expectedHeaders) {
            return $e->throwable instanceof RuntimeException && $e->headers === $expectedHeaders;
        });
    }

    #[Test]
    public function it_sends_message_to_dlq_on_handler_exception_append_context(): void
    {
        Event::fake();

        $context = [
            'context_key' => 'context_value',
            'x-original' => 'overwritten',
            DeadLetterHeaders::ORIGINAL_TOPIC => 'spoofed',
            7 => 'integer key',
            '' => 'empty key',
            'not-a-string' => 3,
        ];

        $fakeHandler = new class($context) implements Handler
        {
            public function __construct(private array $context) {}

            public function __invoke(ConsumerMessage $message, ConsumerContract $consumer): void
            {
                throw new ContextAwareException($this->context, 'fail');
            }
        };

        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test-topic';
        $message->payload = '{"body": "message payload"}';
        $message->offset = 0;
        $message->partition = 1;
        $message->headers = ['x-original' => 'original', 'laravel-kafka::message-id' => 'message-id'];

        Date::setTestNow(Date::createFromTimestampMs(1_800_000_000_123));

        $expectedHeaders = [
            'x-original' => 'overwritten',
            'laravel-kafka::message-id' => 'message-id',
            'context_key' => 'context_value',
            DeadLetterHeaders::ORIGINAL_TOPIC => 'test-topic',
            DeadLetterHeaders::ORIGINAL_PARTITION => '1',
            DeadLetterHeaders::ORIGINAL_OFFSET => '0',
            DeadLetterHeaders::CONSUMER_GROUP => 'group',
            DeadLetterHeaders::ATTEMPTS => '1',
            DeadLetterHeaders::FAILED_AT => '1800000000123',
            DeadLetterHeaders::EXCEPTION_CLASS => ContextAwareException::class,
            DeadLetterHeaders::EXCEPTION_MESSAGE => 'fail',
            DeadLetterHeaders::EXCEPTION_CODE => '0',
        ];

        $this->mockConsumerWithMessage($message);
        $this->mockKafkaProducerForDlq($expectedHeaders);

        $config = new Config(
            broker: 'localhost:9092',
            topics: ['test-topic'],
            securityProtocol: null,
            groupId: 'group',
            handler: new MessageHandler($fakeHandler),
            sasl: null,
            dlq: 'dlq-topic',
            maxMessages: 1,
        );

        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        Event::assertDispatched(MessageSentToDlq::class, function (MessageSentToDlq $e) use ($expectedHeaders) {
            $headers = $e->headers;
            ksort($headers);
            ksort($expectedHeaders);

            // The context can't add headers whose key is empty or not a string, or whose value is not a string.
            return $e->throwable instanceof ContextAwareException && $headers === $expectedHeaders;
        });
    }

    #[Test]
    public function it_stops_consuming_only_after_all_assigned_partitions_reach_eof(): void
    {
        $fakeHandler = new FakeHandler;

        $eofPartitionZero = new Message;
        $eofPartitionZero->err = RD_KAFKA_RESP_ERR__PARTITION_EOF;
        $eofPartitionZero->topic_name = 'test-topic';
        $eofPartitionZero->partition = 0;

        $message = new Message;
        $message->err = RD_KAFKA_RESP_ERR_NO_ERROR;
        $message->key = 'key';
        $message->topic_name = 'test-topic';
        $message->payload = '{"body": "message payload"}';
        $message->offset = 0;
        $message->partition = 1;
        $message->headers = [];

        $eofPartitionOne = new Message;
        $eofPartitionOne->err = RD_KAFKA_RESP_ERR__PARTITION_EOF;
        $eofPartitionOne->topic_name = 'test-topic';
        $eofPartitionOne->partition = 1;

        $this->mockConsumerWithMessagesAndPartitions(
            [new TopicPartition('test-topic', 0), new TopicPartition('test-topic', 1)],
            $eofPartitionZero,
            $message,
            $eofPartitionOne,
        );

        $this->mockProducer();

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: new MessageHandler($fakeHandler),
            sasl: null,
            dlq: null,
            stopAfterLastMessage: true,
        );

        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        // The EOF on partition 0 must not stop the consumer, since partition 1
        // still had a message to be consumed at that point.
        $this->assertSame(1, $consumer->consumedMessagesCount());
        $this->assertInstanceOf(ConsumedMessage::class, $fakeHandler->lastMessage());
    }

    #[Test]
    public function it_marks_a_partition_as_not_drained_when_a_new_message_arrives_after_eof(): void
    {
        $fakeHandler = new FakeHandler;

        $eofPartitionZero = new Message;
        $eofPartitionZero->err = RD_KAFKA_RESP_ERR__PARTITION_EOF;
        $eofPartitionZero->topic_name = 'test-topic';
        $eofPartitionZero->partition = 0;

        $messagePartitionZero = new Message;
        $messagePartitionZero->err = RD_KAFKA_RESP_ERR_NO_ERROR;
        $messagePartitionZero->key = 'key';
        $messagePartitionZero->topic_name = 'test-topic';
        $messagePartitionZero->payload = '{"body": "message payload"}';
        $messagePartitionZero->offset = 1;
        $messagePartitionZero->partition = 0;
        $messagePartitionZero->headers = [];

        $eofPartitionOne = new Message;
        $eofPartitionOne->err = RD_KAFKA_RESP_ERR__PARTITION_EOF;
        $eofPartitionOne->topic_name = 'test-topic';
        $eofPartitionOne->partition = 1;

        $messagePartitionOne = new Message;
        $messagePartitionOne->err = RD_KAFKA_RESP_ERR_NO_ERROR;
        $messagePartitionOne->key = 'key';
        $messagePartitionOne->topic_name = 'test-topic';
        $messagePartitionOne->payload = '{"body": "message payload"}';
        $messagePartitionOne->offset = 1;
        $messagePartitionOne->partition = 1;
        $messagePartitionOne->headers = [];

        $finalEofPartitionZero = new Message;
        $finalEofPartitionZero->err = RD_KAFKA_RESP_ERR__PARTITION_EOF;
        $finalEofPartitionZero->topic_name = 'test-topic';
        $finalEofPartitionZero->partition = 0;

        $finalEofPartitionOne = new Message;
        $finalEofPartitionOne->err = RD_KAFKA_RESP_ERR__PARTITION_EOF;
        $finalEofPartitionOne->topic_name = 'test-topic';
        $finalEofPartitionOne->partition = 1;

        // Partition 0 reaches EOF but receives a new message afterwards, so the
        // EOF received for partition 1 alone must not stop the consumer.
        $this->mockConsumerWithMessagesAndPartitions(
            [new TopicPartition('test-topic', 0), new TopicPartition('test-topic', 1)],
            $eofPartitionZero,
            $messagePartitionZero,
            $eofPartitionOne,
            $messagePartitionOne,
            $finalEofPartitionZero,
            $finalEofPartitionOne,
        );

        $this->mockProducer();

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: new MessageHandler($fakeHandler),
            sasl: null,
            dlq: null,
            stopAfterLastMessage: true,
        );

        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        $this->assertSame(2, $consumer->consumedMessagesCount());
    }

    #[Test]
    public function it_stops_consuming_on_timeout_when_stop_after_last_message_is_enabled(): void
    {
        $fakeHandler = new FakeHandler;

        $timedOut = new Message;
        $timedOut->err = RD_KAFKA_RESP_ERR__TIMED_OUT;

        $this->mockConsumerWithMessagesAndPartitions(
            [new TopicPartition('test-topic', 0), new TopicPartition('test-topic', 1)],
            $timedOut,
        );

        $this->mockProducer();

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: new MessageHandler($fakeHandler),
            sasl: null,
            dlq: null,
            stopAfterLastMessage: true,
        );

        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        $this->assertSame(0, $consumer->consumedMessagesCount());
        $this->assertNull($fakeHandler->lastMessage());
    }

    #[Test]
    public function it_does_not_stop_consuming_on_timeout_before_partitions_are_assigned(): void
    {
        $fakeHandler = new FakeHandler;

        $timedOutWhileJoining = new Message;
        $timedOutWhileJoining->err = RD_KAFKA_RESP_ERR__TIMED_OUT;

        $timedOut = new Message;
        $timedOut->err = RD_KAFKA_RESP_ERR__TIMED_OUT;

        $messages = [$timedOutWhileJoining, $this->makeMessage('ok', offset: 0), $timedOut];
        $assignments = [[], [new TopicPartition('test-topic', 0)]];

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->times(3)->andReturnUsing(function () use (&$messages) {
            return array_shift($messages);
        });
        $mockedKafkaConsumer->shouldReceive('commit');
        $mockedKafkaConsumer->shouldReceive('getAssignment')->twice()->andReturnUsing(function () use (&$assignments) {
            return array_shift($assignments);
        });

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $config = new Config(
            broker: 'broker',
            topics: ['test-topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            handler: new MessageHandler($fakeHandler),
            sasl: null,
            dlq: null,
            stopAfterLastMessage: true,
        );

        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        $this->assertSame(1, $consumer->consumedMessagesCount());
        $this->assertInstanceOf(ConsumedMessage::class, $fakeHandler->lastMessage());
    }

    #[Test]
    public function it_skips_and_commits_failed_messages_when_skipping_is_enabled(): void
    {
        Event::fake();

        $message = $this->makeMessage('failing', offset: 0);

        $mockedTopic = m::mock(KafkaConsumerTopic::class);
        $mockedTopic->shouldReceive('offsetStore')->once()->with(0, 0);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->andReturn($message);
        $mockedKafkaConsumer->shouldNotReceive('commit');
        $mockedKafkaConsumer->shouldReceive('newTopic')->once()->with('test-topic')->andReturn($mockedTopic);
        $mockedKafkaConsumer->shouldReceive('close')->once();

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $consumer = new Consumer($this->configForFailingHandler(maxMessages: 1, skipFailedMessages: true), new JsonDeserializer);
        $consumer->consume();

        $this->assertSame(1, $consumer->consumedMessagesCount());
        Event::assertDispatched(MessageSkipped::class, fn (MessageSkipped $event) => $event->message->getOffset() === 0
            && $event->message->getBody() === ['body' => 'failing']
            && $event->message->getAttempts() === 1
            && $event->throwable instanceof RuntimeException);
    }

    #[Test]
    public function it_stops_consuming_without_committing_the_failed_message_by_default(): void
    {
        $processed = $this->makeMessage('ok', offset: 0);
        $failing = $this->makeMessage('failing', offset: 1);
        $neverConsumed = $this->makeMessage('ok', offset: 2);

        $mockedTopic = m::mock(KafkaConsumerTopic::class);
        $mockedTopic->shouldReceive('offsetStore')->once()->with(0, 0);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->twice()->andReturn($processed, $failing, $neverConsumed);
        $mockedKafkaConsumer->shouldNotReceive('commit');
        $mockedKafkaConsumer->shouldReceive('newTopic')->once()->with('test-topic')->andReturn($mockedTopic);
        $mockedKafkaConsumer->shouldReceive('close')->once();

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $consumer = new Consumer($this->configForFailingHandler(), new JsonDeserializer);

        try {
            $consumer->consume();

            $this->fail('The consumer should stop when a message fails.');
        } catch (ConsumerException $exception) {
            $this->assertInstanceOf(RuntimeException::class, $exception->getPrevious());
            $this->assertStringContainsString('offset [1] of topic [test-topic] partition [0]', $exception->getMessage());
        }
    }

    #[Test]
    public function it_stops_consuming_without_committing_the_failed_message_by_default_with_manual_commit(): void
    {
        $failing = $this->makeMessage('failing', offset: 0);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($failing);
        $mockedKafkaConsumer->shouldNotReceive('commit');
        $mockedKafkaConsumer->shouldNotReceive('newTopic');
        $mockedKafkaConsumer->shouldReceive('close')->once();

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $consumer = new Consumer($this->configForFailingHandler(autoCommit: false), new JsonDeserializer);

        $this->expectException(ConsumerException::class);

        $consumer->consume();
    }

    #[Test]
    public function it_skips_failed_messages_that_match_the_skip_condition(): void
    {
        $failing = $this->makeMessage('failing', offset: 0);

        $mockedTopic = m::mock(KafkaConsumerTopic::class);
        $mockedTopic->shouldReceive('offsetStore')->once()->with(0, 0);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($failing);
        $mockedKafkaConsumer->shouldNotReceive('commit');
        $mockedKafkaConsumer->shouldReceive('newTopic')->once()->with('test-topic')->andReturn($mockedTopic);
        $mockedKafkaConsumer->shouldReceive('close')->once();

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $exceptions = [];
        $config = $this->configForFailingHandler(maxMessages: 1, skipFailedMessages: function (Throwable $throwable) use (&$exceptions) {
            $exceptions[] = $throwable;

            return $throwable instanceof RuntimeException;
        });
        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        $this->assertSame(1, $consumer->consumedMessagesCount());
        $this->assertCount(1, $exceptions);
        $this->assertInstanceOf(RuntimeException::class, $exceptions[0]);
    }

    #[Test]
    public function it_stops_consuming_when_the_failure_does_not_match_the_skip_condition(): void
    {
        $failing = $this->makeMessage('failing', offset: 0);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($failing);
        $mockedKafkaConsumer->shouldNotReceive('commit');
        $mockedKafkaConsumer->shouldNotReceive('newTopic');
        $mockedKafkaConsumer->shouldReceive('close')->once();

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $config = $this->configForFailingHandler(skipFailedMessages: fn (Throwable $throwable) => $throwable instanceof LogicException);

        $this->expectException(ConsumerException::class);

        (new Consumer($config, new JsonDeserializer))->consume();
    }

    #[Test]
    public function it_sends_failed_messages_to_the_dlq_instead_of_stopping(): void
    {
        Event::fake();

        $failing = $this->makeMessage('failing', offset: 0);

        $mockedTopic = m::mock(KafkaConsumerTopic::class);
        $mockedTopic->shouldReceive('offsetStore')->once()->with(0, 0);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($failing);
        $mockedKafkaConsumer->shouldNotReceive('commit');
        $mockedKafkaConsumer->shouldReceive('newTopic')->once()->with('test-topic')->andReturn($mockedTopic);
        $mockedKafkaConsumer->shouldReceive('close')->once();

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);
        $this->mockKafkaProducerForDlq([]);

        $consumer = new Consumer($this->configForFailingHandler(maxMessages: 1, dlq: 'test-topic-dlq'), new JsonDeserializer);
        $consumer->consume();

        Event::assertDispatched(MessageSentToDlq::class);
    }

    #[Test]
    public function it_retries_the_handler_of_a_failed_message_waiting_for_the_backoff(): void
    {
        Sleep::fake();

        $failing = $this->makeMessage('failing', offset: 0);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($failing);
        $mockedKafkaConsumer->shouldNotReceive('commit');
        $mockedKafkaConsumer->shouldReceive('newTopic')->once()->andReturn(m::mock(KafkaConsumerTopic::class, ['offsetStore' => null]));

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $config = $this->configForFailingHandler(maxMessages: 1, retries: 3, backoff: 100, failures: 2);
        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        $this->assertSame(3, $this->failingHandler->attempts);
        $this->assertSame([1, 2, 3], $this->failingHandler->receivedAttempts);
        Sleep::assertSequence([Sleep::for(100)->milliseconds(), Sleep::for(100)->milliseconds()]);
    }

    #[Test]
    public function it_handles_a_message_as_failed_once_all_retries_are_used(): void
    {
        Sleep::fake();

        $failing = $this->makeMessage('failing', offset: 0);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($failing);
        $mockedKafkaConsumer->shouldNotReceive('commit');
        $mockedKafkaConsumer->shouldReceive('close')->once();

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $config = $this->configForFailingHandler(retries: 2);
        $consumer = new Consumer($config, new JsonDeserializer);

        try {
            $consumer->consume();

            $this->fail('The consumer should stop once all retries are used.');
        } catch (ConsumerException) {
            $this->assertSame(3, $this->failingHandler->attempts);
        }
    }

    #[Test]
    public function it_sends_a_message_to_the_dlq_only_once_all_retries_are_used(): void
    {
        Event::fake();
        Sleep::fake();

        $failing = $this->makeMessage('failing', offset: 0);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($failing);
        $mockedKafkaConsumer->shouldNotReceive('commit');
        $mockedKafkaConsumer->shouldReceive('newTopic')->andReturn(m::mock(KafkaConsumerTopic::class, ['offsetStore' => null]));

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);
        $this->mockKafkaProducerForDlq([]);

        $config = $this->configForFailingHandler(maxMessages: 1, dlq: 'test-topic-dlq', retries: 2);
        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        $this->assertSame(3, $this->failingHandler->attempts);
        Event::assertDispatchedTimes(MessageSentToDlq::class, 1);
    }

    #[Test]
    public function it_retries_only_failures_that_match_the_retry_condition(): void
    {
        Sleep::fake();

        $failing = $this->makeMessage('failing', offset: 0);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($failing);
        $mockedKafkaConsumer->shouldNotReceive('commit');
        $mockedKafkaConsumer->shouldReceive('newTopic')->once()->andReturn(m::mock(KafkaConsumerTopic::class, ['offsetStore' => null]));

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $exceptions = [];
        $config = $this->configForFailingHandler(maxMessages: 1, skipFailedMessages: true, retries: 3, backoff: 100, retryWhen: function (Throwable $throwable) use (&$exceptions) {
            $exceptions[] = $throwable;

            return $throwable instanceof LogicException;
        });
        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        $this->assertSame(1, $this->failingHandler->attempts);
        $this->assertCount(1, $exceptions);
        $this->assertInstanceOf(RuntimeException::class, $exceptions[0]);
        Sleep::assertNeverSlept();
    }

    #[Test]
    public function it_stops_retrying_when_the_consumer_is_asked_to_stop(): void
    {
        Sleep::fake();

        $failing = $this->makeMessage('failing', offset: 0);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($failing);
        $mockedKafkaConsumer->shouldNotReceive('commit');

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $config = $this->configForFailingHandler(retries: 3, stopConsumingOnFailure: true, skipFailedMessages: true);
        $consumer = new Consumer($config, new JsonDeserializer);
        $consumer->consume();

        $this->assertSame(1, $this->failingHandler->attempts);
        Sleep::assertNeverSlept();
    }

    #[Test]
    public function it_does_not_fetch_the_next_message_when_handling_a_message_times_out(): void
    {
        $timeout = new RdKafkaException('Request timed out', RD_KAFKA_RESP_ERR_REQUEST_TIMED_OUT);

        $mockedTopic = m::mock(KafkaConsumerTopic::class);
        $mockedTopic->shouldReceive('offsetStore')->once()->andThrow($timeout);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($this->makeMessage('ok', offset: 0));
        $mockedKafkaConsumer->shouldReceive('newTopic')->andReturn($mockedTopic);

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $consumer = new Consumer($this->configForFailingHandler(), new JsonDeserializer);

        $this->expectExceptionObject($timeout);

        $consumer->consume();
    }

    #[Test]
    public function it_reports_a_failure_to_close_the_consumer_without_hiding_the_consumer_exception(): void
    {
        $closeFailure = new RdKafkaException('Could not close the consumer');

        $handler = m::mock(ExceptionHandler::class);
        $handler->shouldReceive('shouldReport')->andReturnTrue();
        $handler->shouldReceive('report')->once()->with(m::type(RuntimeException::class));
        $handler->shouldReceive('report')->once()->with($closeFailure);
        $this->app->instance(ExceptionHandler::class, $handler);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($this->makeMessage('failing', offset: 0));
        $mockedKafkaConsumer->shouldReceive('close')->once()->andThrow($closeFailure);

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $consumer = new Consumer($this->configForFailingHandler(autoCommit: false), new JsonDeserializer);

        $this->expectException(ConsumerException::class);

        $consumer->consume();
    }

    #[Test]
    public function it_notifies_the_failure_callback_before_handling_the_message_as_failed(): void
    {
        Event::fake();
        Sleep::fake();

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($this->makeMessage('failing', offset: 0));

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $failures = [];

        $config = $this->configForFailingHandler(maxMessages: 1, retries: 1, skipFailedMessages: true, onFailure: function (ConsumerMessage $message, Throwable $exception) use (&$failures) {
            $failures[] = [$message->getBody(), $message->getAttempts(), $exception->getMessage()];
        });

        (new Consumer($config, new JsonDeserializer))->consume();

        $this->assertSame([[['body' => 'failing'], 2, 'fail']], $failures);
        Event::assertDispatched(MessageSkipped::class);
    }

    #[Test]
    public function it_reports_a_failed_message_once_after_its_retries_with_the_message_as_log_context(): void
    {
        Event::fake();
        Sleep::fake();

        $reported = [];
        $this->app->make(ExceptionHandler::class)->reportable(function (Throwable $exception) use (&$reported) {
            $reported[] = [$exception->getMessage(), Context::get('kafka')];

            return false;
        });

        Context::add('kafka', 'set by the application');

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($this->makeMessage('failing', offset: 7));

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $consumer = new Consumer($this->configForFailingHandler(maxMessages: 1, retries: 2, skipFailedMessages: true), new JsonDeserializer);
        $consumer->consume();

        $this->assertSame([['fail', [
            'consumer' => $consumer->getName(),
            'connection' => $consumer->getConnectionName(),
            'group' => 'group',
            'topic' => 'test-topic',
            'partition' => 0,
            'offset' => 7,
            'attempts' => 3,
        ]]], $reported);
        $this->assertSame('set by the application', Context::get('kafka'));
    }

    #[Test]
    public function it_reports_a_message_sent_to_the_dlq_once(): void
    {
        Event::fake();
        Exceptions::fake();

        $mockedTopic = m::mock(KafkaConsumerTopic::class);
        $mockedTopic->shouldReceive('offsetStore');

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($this->makeMessage('failing', offset: 0));
        $mockedKafkaConsumer->shouldReceive('newTopic')->andReturn($mockedTopic);
        $mockedKafkaConsumer->shouldReceive('close');

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);
        $this->mockKafkaProducerForDlq([]);

        (new Consumer($this->configForFailingHandler(maxMessages: 1, dlq: 'test-topic-dlq'), new JsonDeserializer))->consume();

        Exceptions::assertReportedCount(1);
    }

    #[Test]
    public function errors_reported_by_kafka_keep_their_topic_and_partition_as_context(): void
    {
        $message = new Message;
        $message->err = RD_KAFKA_RESP_ERR_UNKNOWN_TOPIC_OR_PART;
        $message->topic_name = 'test-topic';
        $message->partition = 2;

        $this->assertSame(['topic' => 'test-topic', 'partition' => 2], ConsumerException::fromKafkaError($message)->context());

        $error = new Message;
        $error->err = RD_KAFKA_RESP_ERR__TRANSPORT;

        $this->assertSame(['topic' => null, 'partition' => null], ConsumerException::fromKafkaError($error)->context());
    }

    #[Test]
    public function it_reports_exceptions_thrown_by_the_failure_callback_without_changing_the_outcome(): void
    {
        Event::fake();

        $callbackFailure = new RuntimeException('callback failed');

        $handler = m::mock(ExceptionHandler::class);
        $handler->shouldReceive('shouldReport')->andReturnTrue();
        $handler->shouldReceive('report')->once()->with(m::on(fn ($e) => $e->getMessage() === 'fail'));
        $handler->shouldReceive('report')->once()->with($callbackFailure);
        $this->app->instance(ExceptionHandler::class, $handler);

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($this->makeMessage('failing', offset: 0));

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $config = $this->configForFailingHandler(maxMessages: 1, skipFailedMessages: true, onFailure: fn () => throw $callbackFailure);

        (new Consumer($config, new JsonDeserializer))->consume();

        Event::assertDispatched(MessageSkipped::class);
    }

    #[Test]
    public function it_does_not_store_the_offset_when_the_message_could_not_be_sent_to_the_dlq(): void
    {
        $mockedTopic = m::mock(KafkaConsumerTopic::class);
        $mockedTopic->shouldNotReceive('offsetStore');

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($this->makeMessage('failing', offset: 0));
        $mockedKafkaConsumer->shouldReceive('newTopic')->andReturn($mockedTopic);

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $producerTopic = m::mock(ProducerTopic::class);
        $producerTopic->shouldReceive('producev')->once();

        $kafkaProducer = m::mock(KafkaProducer::class);
        $kafkaProducer->shouldReceive('newTopic')->with('test-topic-dlq')->andReturn($producerTopic);
        $kafkaProducer->shouldReceive('poll');
        $kafkaProducer->shouldReceive('flush')->andReturn(RD_KAFKA_RESP_ERR__TIMED_OUT);

        $this->app->bind(KafkaProducer::class, fn () => $kafkaProducer);

        $consumer = new Consumer($this->configForFailingHandler(dlq: 'test-topic-dlq'), new JsonDeserializer);

        $this->expectException(CouldNotPublishMessage::class);

        $consumer->consume();
    }

    #[Test]
    public function it_does_not_store_the_offset_when_the_dlq_rejects_the_message(): void
    {
        $mockedTopic = m::mock(KafkaConsumerTopic::class);
        $mockedTopic->shouldNotReceive('offsetStore');

        $mockedKafkaConsumer = $this->mockKafkaConsumer();
        $mockedKafkaConsumer->shouldReceive('subscribe')->andReturnSelf();
        $mockedKafkaConsumer->shouldReceive('consume')->once()->andReturn($this->makeMessage('failing', offset: 0));
        $mockedKafkaConsumer->shouldReceive('newTopic')->andReturn($mockedTopic);

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);

        $producerTopic = m::mock(ProducerTopic::class);
        $producerTopic->shouldReceive('producev')->once();

        // The flush succeeds, as no message is left in the queue, but the delivery report says Kafka rejected it.
        $consumer = null;
        $kafkaProducer = m::mock(KafkaProducer::class);
        $kafkaProducer->shouldReceive('newTopic')->with('test-topic-dlq')->andReturn($producerTopic);
        $kafkaProducer->shouldReceive('poll');
        $kafkaProducer->shouldReceive('flush')->andReturnUsing(function () use (&$consumer) {
            $rejected = new Message;
            $rejected->err = RD_KAFKA_RESP_ERR_TOPIC_AUTHORIZATION_FAILED;
            $rejected->topic_name = 'test-topic-dlq';
            $rejected->partition = 0;
            $rejected->headers = [];
            $rejected->opaque = '0';

            $producer = $this->getPropertyWithReflection('deadLetterQueueProducer', $consumer);
            (new ReflectionMethod($producer, 'handleDeliveryReport'))->invoke($producer, $rejected);

            return RD_KAFKA_RESP_ERR_NO_ERROR;
        });

        $this->app->bind(KafkaProducer::class, fn () => $kafkaProducer);

        $consumer = new Consumer($this->configForFailingHandler(maxMessages: 1, dlq: 'test-topic-dlq'), new JsonDeserializer);

        $this->expectException(CouldNotPublishMessage::class);
        $this->expectExceptionCode(RD_KAFKA_RESP_ERR_TOPIC_AUTHORIZATION_FAILED);

        $consumer->consume();
    }

    private function makeMessage(string $payload, int $offset): Message
    {
        $message = new Message;
        $message->err = 0;
        $message->key = 'key';
        $message->topic_name = 'test-topic';
        $message->payload = json_encode(['body' => $payload]);
        $message->offset = $offset;
        $message->partition = 0;
        $message->headers = [];

        return $message;
    }

    private function configForFailingHandler(
        ?int $maxMessages = null,
        bool|Closure $skipFailedMessages = false,
        bool $autoCommit = true,
        ?string $dlq = null,
        int $retries = 0,
        int $backoff = 0,
        int $failures = PHP_INT_MAX,
        bool $stopConsumingOnFailure = false,
        ?Closure $onFailure = null,
        ?Closure $retryWhen = null,
    ): Config {
        $handler = new class($failures, $stopConsumingOnFailure) implements Handler
        {
            public int $attempts = 0;

            /** @var list<int> */
            public array $receivedAttempts = [];

            public function __construct(private readonly int $failures, private readonly bool $stopConsumingOnFailure) {}

            public function __invoke(ConsumerMessage $message, ConsumerContract $consumer): void
            {
                $this->receivedAttempts[] = $message->getAttempts();

                if ($message->getBody()['body'] !== 'failing' || ++$this->attempts > $this->failures) {
                    return;
                }

                if ($this->stopConsumingOnFailure) {
                    $consumer->stopConsuming();
                }

                throw new RuntimeException('fail');
            }
        };

        $this->failingHandler = $handler;

        return new Config(
            broker: 'localhost:9092',
            topics: ['test-topic'],
            securityProtocol: null,
            groupId: 'group',
            handler: new MessageHandler($handler, [], $onFailure),
            sasl: null,
            dlq: $dlq,
            maxMessages: $maxMessages,
            autoCommit: $autoCommit,
            skipFailedMessages: $skipFailedMessages,
            failedMessageRetries: $retries,
            failedMessageRetryBackoff: $backoff,
            failedMessageRetryWhen: $retryWhen,
        );
    }

    private function mockConsumerWithMessagesAndPartitions(array $partitions, Message ...$messages): void
    {
        $mockedKafkaConsumer = $this->mockKafkaConsumer()
            ->shouldReceive('subscribe')
            ->andReturn(m::self())
            ->shouldReceive('consume')
            ->withAnyArgs()
            ->andReturnUsing(function () use (&$messages) {
                return array_splice($messages, 0, 1)[0] ?? null;
            })
            ->shouldReceive('commit')
            ->andReturn()
            ->shouldReceive('getAssignment')
            ->andReturn($partitions)
            ->getMock();

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);
    }

    private function mockConsumerWithMessageAndPartitions(Message $message, array $partitions): void
    {
        $mockedKafkaConsumer = $this->mockKafkaConsumer()
            ->shouldReceive('subscribe')
            ->andReturn(m::self())
            ->shouldReceive('consume')
            ->withAnyArgs()
            ->andReturn($message)
            ->shouldReceive('commit')
            ->andReturn()
            ->shouldReceive('getAssignment')
            ->andReturn($partitions)
            ->getMock();

        $this->app->bind(KafkaConsumer::class, fn () => $mockedKafkaConsumer);
    }
}
