<?php declare(strict_types=1);

namespace Junges\Kafka\Contracts;

use Junges\Kafka\Events\MessageDeliveryFailed;

interface Producer
{
    /**
     * Queue the given message to be delivered to Kafka. The message is delivered
     * in the background, call flush() to wait until every message is delivered.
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
     * Get the delivery failure of a message queued after the given number of messages, if Kafka did not deliver one of
     * them, which is the failure of the last of them when several failed. The messages published in a transaction are
     * not checked, as committing the transaction fails when one of them is not delivered.
     */
    public function failedDeliveryAfter(int $producedMessages): ?MessageDeliveryFailed;

    /**
     * Wait until every queued message is delivered to Kafka.
     *
     * @throws \Junges\Kafka\Exceptions\CouldNotPublishMessage
     */
    public function flush(): void;

    /**
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionShouldBeRetriedException
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionFatalErrorException
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionShouldBeAbortedException
     */
    public function beginTransaction(int $timeoutInMilliseconds = 1000): void;

    /**
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionShouldBeRetriedException
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionFatalErrorException
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionShouldBeAbortedException
     */
    public function abortTransaction(int $timeoutInMilliseconds = 1000): void;

    /**
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionShouldBeRetriedException
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionFatalErrorException
     * @throws \Junges\Kafka\Exceptions\Transactions\TransactionShouldBeAbortedException
     */
    public function commitTransaction(int $timeoutInMilliseconds = 1000): void;
}
