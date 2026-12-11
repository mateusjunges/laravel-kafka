<?php declare(strict_types=1);

namespace Junges\Kafka\Contracts;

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

    /**
     * Wait until every queued message is delivered to Kafka.
     *
     * @throws \Junges\Kafka\Exceptions\CouldNotPublishMessage
     */
    public function flush(): void;

    /** Whether the producer hit a fatal error, after which librdkafka can't use it anymore, so the connection replaces it. */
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
