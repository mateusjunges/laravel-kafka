<?php declare(strict_types=1);

namespace Junges\Kafka\Contracts;

use Junges\Kafka\Events\MessageDeliveryFailed;

interface Producer
{
    /**
     * Queue the given message to be delivered to Kafka. The message is delivered
     * in the background, call flush() to wait until every message is delivered.
     *
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionRequired
     */
    public function produce(ProducerMessage $message, ?MessageSerializer $serializer = null): void;

    /**
     * Deliver the given message to Kafka right away, waiting until Kafka acknowledges it.
     *
     * @throws \Junges\Kafka\Exceptions\CouldNotPublishMessage when the message is not delivered.
     */
    public function produceSync(ProducerMessage $message, ?MessageSerializer $serializer = null): void;

    /** Get how many messages were queued on this producer, to check later whether the messages queued from then on were delivered. */
    public function producedMessages(): int;

    /**
     * Get and forget the delivery failures of the messages queued between the given positions, so each one is thrown or
     * reported once. Messages published in a transaction are not tracked, as committing the transaction fails instead.
     *
     * @internal
     *
     * @return list<MessageDeliveryFailed>
     */
    public function pullFailedDeliveries(int $from = 0, ?int $until = null): array;

    /**
     * Wait until every queued message is delivered to Kafka.
     *
     * @throws \Junges\Kafka\Exceptions\CouldNotPublishMessage
     */
    public function flush(): void;

    /** Whether the producer hit a fatal error, after which librdkafka can't use it anymore. */
    public function hasFatalError(): bool;

    /**
     * Start a transaction. The first one also initializes the transactions of the producer, waiting for the given
     * timeout, or for the transaction timeout of the connection when none is given.
     *
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionShouldBeRetriedException
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionFatalErrorException
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionShouldBeAbortedException
     * @throws \RdKafka\KafkaErrorException
     */
    public function beginTransaction(?int $timeoutInMilliseconds = null): void;

    /**
     * Abort the transaction, waiting for the given timeout, or for the transaction timeout of the connection.
     *
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionShouldBeRetriedException
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionFatalErrorException
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionShouldBeAbortedException
     * @throws \RdKafka\KafkaErrorException
     */
    public function abortTransaction(?int $timeoutInMilliseconds = null): void;

    /**
     * Commit the transaction, waiting for the given timeout, or for the transaction timeout of the connection.
     *
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionShouldBeRetriedException
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionFatalErrorException
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionShouldBeAbortedException
     * @throws \RdKafka\KafkaErrorException
     */
    public function commitTransaction(?int $timeoutInMilliseconds = null): void;
}
