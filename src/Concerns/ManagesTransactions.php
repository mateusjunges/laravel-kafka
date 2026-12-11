<?php declare(strict_types=1);

namespace Junges\Kafka\Concerns;

use Junges\Kafka\Exceptions\Transactions\TransactionFatalErrorException;
use Junges\Kafka\Exceptions\Transactions\TransactionShouldBeAbortedException;
use Junges\Kafka\Exceptions\Transactions\TransactionShouldBeRetriedException;
use RdKafka\KafkaErrorException;

/** @mixin \Junges\Kafka\Producers\Producer */
trait ManagesTransactions
{
    /**
     * @throws TransactionShouldBeRetriedException
     * @throws TransactionFatalErrorException
     * @throws TransactionShouldBeAbortedException
     */
    public function beginTransaction(?int $timeoutInMilliseconds = null): void
    {
        try {
            if (! $this->transactionInitialized) {
                $this->producer->initTransactions($timeoutInMilliseconds ?? $this->config->transactionTimeoutInMs);
                $this->transactionInitialized = true;
            }

            $this->producer->beginTransaction();
            $this->inTransaction = true;
        } catch (KafkaErrorException $exception) {
            $this->handleTransactionException($exception);
        }
    }

    /**
     * @throws TransactionShouldBeRetriedException
     * @throws TransactionFatalErrorException
     * @throws TransactionShouldBeAbortedException
     */
    public function abortTransaction(?int $timeoutInMilliseconds = null): void
    {
        // librdkafka stops accepting messages once the transaction is being aborted or committed, even if that fails.
        $this->inTransaction = false;

        try {
            $this->producer->abortTransaction($timeoutInMilliseconds ?? $this->config->transactionTimeoutInMs);
        } catch (KafkaErrorException $exception) {
            $this->handleTransactionException($exception);
        }
    }

    /**
     * @throws TransactionShouldBeRetriedException
     * @throws TransactionFatalErrorException
     * @throws TransactionShouldBeAbortedException
     */
    public function commitTransaction(?int $timeoutInMilliseconds = null): void
    {
        $this->inTransaction = false;

        try {
            $this->producer->commitTransaction($timeoutInMilliseconds ?? $this->config->transactionTimeoutInMs);
        } catch (KafkaErrorException $exception) {
            $this->handleTransactionException($exception);
        }
    }

    /**
     * Errors that are neither retriable, nor require an abort, nor fatal, like starting a transaction while
     * another one is running, are thrown as they are, as the producer can still be used.
     *
     * @throws TransactionShouldBeRetriedException
     * @throws TransactionShouldBeAbortedException
     * @throws TransactionFatalErrorException
     * @throws KafkaErrorException
     */
    private function handleTransactionException(KafkaErrorException $exception): void
    {
        if ($exception->isRetriable() === true) {
            throw TransactionShouldBeRetriedException::new($exception);
        }

        if ($exception->transactionRequiresAbort() === true) {
            throw TransactionShouldBeAbortedException::new($exception);
        }

        if ($exception->isFatal() !== true) {
            throw $exception;
        }

        $this->hasFatalError = true;
        $this->transactionInitialized = false;
        $this->inTransaction = false;

        throw TransactionFatalErrorException::new($exception);
    }
}
