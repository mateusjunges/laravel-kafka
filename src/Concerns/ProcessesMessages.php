<?php declare(strict_types=1);

namespace Junges\Kafka\Concerns;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\Context;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Events\MessageConsumed;
use Junges\Kafka\Events\MessageFailed;
use Junges\Kafka\Events\MessageSkipped;
use Junges\Kafka\Events\RetryingMessage;
use Junges\Kafka\Exceptions\ConsumerException;
use RdKafka\Message;
use Throwable;

/**
 * The message pipeline shared by the consumer and the faked consumer, so both handle messages the
 * same way: the handler is retried while it fails, and a message that still fails is sent to the
 * dead letter queue, skipped, or stops the consumer. Classes using it provide the $config,
 * $dispatcher and $stopRequested properties.
 */
trait ProcessesMessages
{
    /** Send a failed message to the dead letter queue. */
    abstract private function sendToDeadLetterQueue(ConsumerMessage $message, Throwable $throwable, ?Message $kafkaMessage): void;

    /** Pass a message to the handler. The consumer overrides it to deliver the messages the handler publishes. */
    private function runHandler(ConsumerMessage $message): void
    {
        $this->config->getHandler()->handle($message, $this);
    }

    /**
     * The handler is called again while it fails and has retries left, waiting for the backoff between
     * attempts, with a copy of the message holding the attempt number. Retries stop early when the
     * consumer is asked to stop consuming, or when the exception does not match the retry condition
     * given to the consumer builder. A ConsumerException, thrown when the consumer can't go on, stops
     * it right away, without retrying the message or handling it as failed.
     *
     * @throws ConsumerException
     */
    private function processMessage(ConsumerMessage $message, ?Message $kafkaMessage = null): void
    {
        $handledMessage = null;

        try {
            retry(
                $this->config->getFailedMessageRetries() + 1,
                function (int $attempt) use ($message, &$handledMessage): void {
                    $handledMessage = $message->withAttempts($attempt);

                    $this->runHandler($handledMessage);
                },
                $this->config->getFailedMessageRetrySleep(),
                function (Throwable $throwable) use (&$handledMessage): bool {
                    if ($throwable instanceof ConsumerException || $this->stopRequested || ! $this->config->shouldRetryFailedMessage($throwable)) {
                        return false;
                    }

                    $this->dispatcher->dispatch(new RetryingMessage($handledMessage, $throwable, $this));

                    return true;
                },
            );

            $this->dispatcher->dispatch(new MessageConsumed($handledMessage, $this));
        } catch (ConsumerException $exception) {
            throw $exception;
        } catch (Throwable $throwable) {
            // The failed message is the one the handler last received.
            $this->handleFailedMessage($handledMessage ?? $message, $throwable, $kafkaMessage);
        }
    }

    /**
     * The failure callback can't change what happens to the failed message, so an exception thrown
     * by it is reported instead of stopping the consumer. Without a dead letter queue, the consumer
     * stops and the offset of the failed message is left uncommitted, so it is consumed again once
     * a consumer resumes from its partition. Skipping the message must be explicitly enabled.
     *
     * @throws ConsumerException
     */
    private function handleFailedMessage(ConsumerMessage $message, Throwable $throwable, ?Message $kafkaMessage = null): void
    {
        $failureReported = $this->reportFailure($message, $throwable);

        $this->dispatcher->dispatch(new MessageFailed($message, $throwable, $this));

        try {
            $this->config->getHandler()->failed($message, $throwable);
        } catch (Throwable $callbackException) {
            $this->reportFailure($message, $callbackException);
        }

        if ($this->config->shouldSendToDlq()) {
            $this->sendToDeadLetterQueue($message, $throwable, $kafkaMessage);
        } elseif ($this->config->shouldSkipFailedMessage($throwable)) {
            $this->dispatcher->dispatch(new MessageSkipped($message, $throwable, $this));
        } else {
            throw ConsumerException::stoppedOnFailure($message, $throwable, failureReported: $failureReported);
        }
    }

    /**
     * The exception is reported as it was thrown, so the reporting rules of the application still apply to it, and the
     * failed message is added to the log context instead. The payload is left out, as it may hold personal data.
     *
     * Returns false when those rules leave the exception unreported.
     */
    private function reportFailure(ConsumerMessage $message, Throwable $throwable): bool
    {
        if (! app(ExceptionHandler::class)->shouldReport($throwable)) {
            return false;
        }

        $hadContext = Context::has('kafka');
        $previousContext = Context::get('kafka');

        Context::add('kafka', [
            'consumer' => $this->getName(),
            'connection' => $this->getConnectionName(),
            'group' => $this->getGroupId(),
            'topic' => $message->getTopicName(),
            'partition' => $message->getPartition(),
            'offset' => $message->getOffset(),
            'attempts' => $message->getAttempts(),
        ]);

        try {
            report($throwable);
        } finally {
            $hadContext ? Context::add('kafka', $previousContext) : Context::forget('kafka');
        }

        return true;
    }
}
