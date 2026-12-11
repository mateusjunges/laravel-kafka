<?php declare(strict_types=1);

namespace Junges\Kafka;

use Closure;
use Junges\Kafka\Concerns\InteractsWithConfigCallbacks;
use Junges\Kafka\Config\Config;
use Junges\Kafka\Config\ConnectionConfig;
use Junges\Kafka\Consumers\Builder as ConsumerBuilder;
use Junges\Kafka\Consumers\PartitionLag;
use Junges\Kafka\Contracts\MessageSerializer;
use Junges\Kafka\Contracts\Producer as ProducerContract;
use Junges\Kafka\Events\MessageDeliveryFailed;
use Junges\Kafka\Exceptions\Transactions\TransactionShouldBeAbortedException;
use Junges\Kafka\Exceptions\Transactions\TransactionShouldBeRetriedException;
use Junges\Kafka\Producers\ManagedProducer;
use Junges\Kafka\Producers\PendingMessage;
use Junges\Kafka\Producers\Producer;
use LogicException;
use RdKafka\KafkaConsumer;
use RdKafka\Metadata\Partition;
use RdKafka\TopicPartition;
use Throwable;

class Connection
{
    use InteractsWithConfigCallbacks {
        setConfigCallback as storeConfigCallback;
    }

    private ?ProducerContract $producer = null;

    private bool $inTransaction = false;

    /**
     * The configure consumer closure applies the configuration every consumer of this connection shares, such as the
     * global middlewares, to the builder of each consumer.
     *
     * @param  (Closure(ConsumerBuilder): void)|null  $configureConsumer
     */
    public function __construct(
        private readonly ConnectionConfig $config,
        private readonly ?Closure $configureConsumer = null,
    ) {}

    public function getName(): string
    {
        return $this->config->name;
    }

    /** Get the connection configuration, including the registered librdkafka callbacks. */
    public function getConfig(): ConnectionConfig
    {
        return $this->config->withCallbacks([...$this->config->callbacks, ...$this->callbacks]);
    }

    /**
     * Start a message that is queued on this connection's producer when sent. Queued
     * messages are flushed when the application terminates or a queued job finishes.
     */
    public function publish(?string $topic = null): PendingMessage
    {
        return new PendingMessage($this, $topic);
    }

    /** Start a message that is flushed as soon as it is sent. */
    public function publishSync(?string $topic = null): PendingMessage
    {
        return new PendingMessage($this, $topic, sync: true);
    }

    /** Start building a consumer using this connection. */
    public function consumer(array $topics = [], ?string $groupId = null): ConsumerBuilder
    {
        $builder = $this->newConsumerBuilder($topics, $groupId);

        if ($this->configureConsumer instanceof Closure) {
            ($this->configureConsumer)($builder);
        }

        return $builder;
    }

    /**
     * Get the producer of this connection. It is created on first use and shared by every
     * message published through this connection, so configuration callbacks must be
     * registered before publishing the first message.
     */
    public function producer(): ProducerContract
    {
        // librdkafka can't use a producer after a fatal error, like being fenced off by a newer transactional producer.
        if ($this->producer instanceof ManagedProducer && $this->producer->hasFatalError()) {
            $this->producer = null;
        }

        return $this->producer ??= $this->makeProducer();
    }

    /**
     * Run the callback in a transaction, so the messages it publishes through this connection are
     * delivered all together, or not at all. Retriable errors starting or committing the transaction
     * are retried, and when Kafka requires the transaction to be aborted, it is aborted and the
     * callback runs again, up to the given number of attempts. When the callback throws, the
     * transaction is aborted. After a fatal error, the producer can't be used anymore, so the next
     * message published through this connection creates a new one.
     *
     * @template TReturn
     *
     * @param  Closure(self): TReturn  $callback
     * @return TReturn
     *
     * @throws Throwable
     */
    public function transaction(Closure $callback, int $attempts = 3): mixed
    {
        if (! $this->config->isTransactional()) {
            throw new LogicException(
                "Transactions require a [transactional.id] in the producer options of the [{$this->getName()}] Kafka connection."
            );
        }

        if ($this->inTransaction) {
            throw new LogicException("A transaction is already running on the [{$this->getName()}] Kafka connection.");
        }

        $this->inTransaction = true;

        try {
            return $this->runTransaction($this->producer(), $callback, $attempts);
        } finally {
            $this->inTransaction = false;
        }
    }

    /**
     * Get how far behind a consumer group is on the given topics, for each of their partitions, comparing the offsets
     * committed by the group with the offsets the next messages published to each partition get. The consumer group
     * is not joined, so its consumers are not rebalanced.
     *
     * @param  list<string>  $topics
     * @return list<PartitionLag>
     *
     * @throws \RdKafka\Exception
     */
    public function lag(string $groupId, array $topics, int $timeoutInMs = 10000): array
    {
        $consumer = $this->makeGroupConsumer($groupId);

        try {
            $partitions = [];

            foreach ($topics as $topic) {
                $metadata = $consumer->getMetadata(false, $consumer->newTopic($topic), $timeoutInMs);

                foreach ($metadata->getTopics() as $topicMetadata) {
                    foreach ($topicMetadata->getPartitions() as $partition) {
                        /** @var Partition $partition */
                        $partitions[] = new TopicPartition($topic, $partition->getId());
                    }
                }
            }

            if ($partitions === []) {
                return [];
            }

            usort($partitions, fn (TopicPartition $a, TopicPartition $b) => [$a->getTopic(), $a->getPartition()] <=> [$b->getTopic(), $b->getPartition()]);

            return array_map(function (TopicPartition $partition) use ($consumer, $timeoutInMs): PartitionLag {
                $low = $high = 0;
                $consumer->queryWatermarkOffsets($partition->getTopic(), $partition->getPartition(), $low, $high, $timeoutInMs);

                // Partitions without a committed offset have a negative one, such as RD_KAFKA_OFFSET_INVALID.
                $committed = $partition->getOffset() >= 0 ? $partition->getOffset() : null;

                return new PartitionLag(
                    topic: $partition->getTopic(),
                    partition: $partition->getPartition(),
                    committedOffset: $committed,
                    lowWatermark: $low,
                    highWatermark: $high,
                    lag: $committed === null ? null : max(0, $high - $committed),
                );
            }, $consumer->getCommittedOffsets($partitions, $timeoutInMs));
        } finally {
            $consumer->close();
        }
    }

    /** Wait until every message queued on this connection is delivered. */
    public function flush(): void
    {
        $this->producer?->flush();
    }

    /**
     * Get how many messages were queued on this connection, to check later whether the messages queued from then on were delivered.
     *
     * @internal
     */
    public function producedMessages(): int
    {
        return $this->producer instanceof ManagedProducer ? $this->producer->producedMessages() : 0;
    }

    /**
     * @internal
     *
     * @return list<MessageDeliveryFailed>
     */
    public function pullFailedDeliveries(int $from = 0, ?int $until = null): array
    {
        return $this->producer instanceof ManagedProducer ? $this->producer->pullFailedDeliveries($from, $until) : [];
    }

    /** Set a callback for the delivery report of each produced message. */
    public function onDeliveryReport(callable $callback): self
    {
        return $this->setConfigCallback('setDrMsgCb', $callback);
    }

    /**
     * The producer is configured when it is created, and librdkafka can't change its configuration
     * afterwards, so a callback registered later would be silently ignored by the producer.
     */
    protected function setConfigCallback(string $method, callable $callback): self
    {
        if ($this->producer instanceof ProducerContract) {
            throw new LogicException(
                "Configuration callbacks must be registered on the [{$this->getName()}] Kafka connection before its producer is created, "
                .'when the first message is published. Register them in the boot method of a service provider.'
            );
        }

        return $this->storeConfigCallback($method, $callback);
    }

    protected function newConsumerBuilder(array $topics, ?string $groupId): ConsumerBuilder
    {
        return ConsumerBuilder::create($this->getConfig(), $topics, $groupId);
    }

    protected function makeProducer(): ProducerContract
    {
        $connection = $this->getConfig();

        return app(Producer::class, [
            'config' => new Config(
                broker: $connection->brokers,
                topics: [],
                securityProtocol: $connection->securityProtocol,
                sasl: $connection->sasl,
                customOptions: $connection->options,
                producerOptions: $connection->producerOptions,
                callbacks: $connection->callbacks,
                flushRetries: $connection->flushRetries,
                flushTimeoutInMs: $connection->flushTimeoutInMs,
                flushRetrySleepInMs: $connection->flushRetrySleepInMs,
                transactionTimeoutInMs: $connection->transactionTimeoutInMs,
                connection: $connection->name,
            ),
            'serializer' => app($connection->serializer ?? MessageSerializer::class),
        ]);
    }

    /**
     * Create a consumer of the given group that only reads offsets. It never subscribes, so it does not join the
     * group, and only keeps the callback providing tokens to authenticate with OAUTHBEARER.
     */
    protected function makeGroupConsumer(string $groupId): KafkaConsumer
    {
        $connection = $this->getConfig();

        $config = new Config(
            broker: $connection->brokers,
            topics: [],
            securityProtocol: $connection->securityProtocol,
            groupId: $groupId,
            sasl: $connection->sasl,
            autoCommit: false,
            customOptions: [...$connection->options, ...$connection->consumerOptions],
            callbacks: array_intersect_key($connection->callbacks, ['setOauthbearerTokenRefreshCb' => true]),
            connection: $connection->name,
        );

        return app(KafkaConsumer::class, ['conf' => $config->makeConf($config->getConsumerOptions())]);
    }

    /**
     * @template TReturn
     *
     * @param  Closure(self): TReturn  $callback
     * @return TReturn
     */
    private function runTransaction(ProducerContract $producer, Closure $callback, int $attempts): mixed
    {
        $retriable = fn (Throwable $exception) => $exception instanceof TransactionShouldBeRetriedException;

        for ($attempt = 1; ; $attempt++) {
            // The first transaction also initializes the producer transactions, which fails with a retriable
            // error while the transaction coordinator is not available yet, for instance on a new cluster.
            retry($attempts, fn () => $producer->beginTransaction(), when: $retriable);

            $committing = false;

            try {
                $result = $callback($this);

                $committing = true;
                retry($attempts, fn () => $producer->commitTransaction(), when: $retriable);

                return $result;
            } catch (Throwable $exception) {
                // After a fatal error, the producer can't be used anymore, so there is no transaction left to abort.
                if ($producer instanceof ManagedProducer && $producer->hasFatalError()) {
                    throw $exception;
                }

                // A commit that timed out on every attempt is still running in librdkafka, which rejects anything
                // else until it ends, and may still succeed. The producer is replaced, and the new one makes Kafka
                // complete or abort the pending transaction when it initializes its transactions.
                if ($committing && $retriable($exception)) {
                    $this->discardProducer($producer);

                    throw $exception;
                }

                $this->abortTransaction($producer, $attempts);

                if (! $exception instanceof TransactionShouldBeAbortedException || $attempt >= $attempts) {
                    throw $exception;
                }
            }
        }
    }

    /** Abort the transaction, retrying retriable errors, and reporting a failure to do so instead of hiding the exception that caused it. */
    private function abortTransaction(ProducerContract $producer, int $attempts): void
    {
        try {
            retry($attempts, fn () => $producer->abortTransaction(), when: fn (Throwable $exception) => $exception instanceof TransactionShouldBeRetriedException);
        } catch (Throwable $exception) {
            // Like a commit, an abort that timed out on every attempt is still running, so the producer is replaced.
            if ($exception instanceof TransactionShouldBeRetriedException) {
                $this->discardProducer($producer);
            }

            report($exception);
        }
    }

    private function discardProducer(ProducerContract $producer): void
    {
        if ($this->producer === $producer) {
            $this->producer = null;
        }
    }
}
