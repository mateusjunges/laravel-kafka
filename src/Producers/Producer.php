<?php declare(strict_types=1);

namespace Junges\Kafka\Producers;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Events\Dispatcher as EventDispatcher;
use Illuminate\Support\Facades\App;
use Junges\Kafka\AbstractMessage;
use Junges\Kafka\Concerns\ManagesTransactions;
use Junges\Kafka\Config\Config;
use Junges\Kafka\Contracts\MessageSerializer;
use Junges\Kafka\Contracts\ProducerMessage;
use Junges\Kafka\Events\CouldNotPublishMessage as CouldNotPublishMessageEvent;
use Junges\Kafka\Events\KafkaErrorOccurred;
use Junges\Kafka\Events\MessageDelivered;
use Junges\Kafka\Events\MessageDeliveryFailed;
use Junges\Kafka\Events\MessagePublished;
use Junges\Kafka\Events\PublishingMessage;
use Junges\Kafka\Events\StatisticsReported;
use Junges\Kafka\Exceptions\CouldNotPublishMessage;
use Junges\Kafka\Exceptions\MessageNotDelivered;
use Junges\Kafka\Exceptions\Transactions\TransactionRequired;
use RdKafka\Conf;
use RdKafka\Exception as RdKafkaException;
use RdKafka\Message;
use RdKafka\Producer as KafkaProducer;
use RdKafka\ProducerTopic;
use Throwable;
use WeakReference;

class Producer implements ManagedProducer
{
    use ManagesTransactions;

    public bool $transactionInitialized = false;

    /** Whether a transaction was started and not committed or aborted yet. */
    private bool $inTransaction = false;

    /** Whether the producer has a transactional id, so it can only publish messages inside a transaction. */
    private readonly bool $transactional;

    private bool $hasFatalError = false;

    private readonly KafkaProducer $producer;

    private readonly Dispatcher $dispatcher;

    /** @var array<string, ProducerTopic> Topic handles, created once per topic. */
    private array $topics = [];

    private readonly string $messageIdKey;

    /** Whether messages were queued since the last flush. */
    private bool $hasQueuedMessages = false;

    /** How many messages were queued on this producer, which is the position of the next one. */
    private int $producedMessages = 0;

    /** @var array<int, MessageDeliveryFailed> Delivery failures by message position, until they are pulled to be thrown or reported. */
    private array $failedDeliveries = [];

    public function __construct(
        private readonly Config $config,
        private readonly MessageSerializer $serializer,
    ) {
        $this->dispatcher = App::make(Dispatcher::class);
        $this->messageIdKey = AbstractMessage::messageIdKey();
        $this->transactional = $this->config->isTransactional();
        $this->producer = app(KafkaProducer::class, [
            'conf' => $this->getConf($this->config->getProducerOptions()),
        ]);
    }

    /**
     * Messages are usually flushed when the application terminates. This is a last
     * resort for producers that outlive it, and it can't throw because there is
     * nothing left to handle the exception, so failures are only dispatched
     * through the CouldNotPublishMessage event.
     */
    public function __destruct()
    {
        try {
            $this->flush();
        } catch (Throwable) {
        }
    }

    /** {@inheritDoc} */
    public function produce(ProducerMessage $message, ?MessageSerializer $serializer = null): void
    {
        if ($this->transactional && ! $this->inTransaction) {
            throw TransactionRequired::forConnection($this->config->getConnectionName());
        }

        if ($this->listensTo(PublishingMessage::class)) {
            $this->dispatcher->dispatch(new PublishingMessage($message, $this->config->getConnectionName()));
        }

        $topic = $this->topics[$message->getTopicName()] ??= $this->producer->newTopic($message->getTopicName());

        $message = ($serializer ?? $this->serializer)->serialize(clone $message);

        $this->produceMessage($topic, $message);
        $this->hasQueuedMessages = true;

        $this->producer->poll(0);
    }

    /**
     * A flush only waits until no message is left in the queue, including the messages Kafka rejected, which are
     * only reported to the delivery report callback, so the delivery report of the message is checked as well.
     *
     * {@inheritDoc}
     */
    public function produceSync(ProducerMessage $message, ?MessageSerializer $serializer = null): void
    {
        $producedMessages = $this->producedMessages;

        $this->produce($message, $serializer);
        $this->flush();

        $failures = $this->pullFailedDeliveries($producedMessages);

        if ($failures === []) {
            return;
        }

        $exception = new MessageNotDelivered(end($failures));

        $this->dispatcher->dispatch(new CouldNotPublishMessageEvent(
            $exception->getCode(),
            $exception->getMessage(),
            $exception,
            $this->config->getConnectionName(),
        ));

        throw $exception;
    }

    /** {@inheritDoc} */
    public function hasFatalError(): bool
    {
        return $this->hasFatalError;
    }

    /** {@inheritDoc} */
    public function producedMessages(): int
    {
        return $this->producedMessages;
    }

    /** {@inheritDoc} */
    public function pullFailedDeliveries(int $from = 0, ?int $until = null): array
    {
        $failures = array_filter(
            $this->failedDeliveries,
            fn (int $position) => $position >= $from && ($until === null || $position < $until),
            ARRAY_FILTER_USE_KEY,
        );

        $this->failedDeliveries = array_diff_key($this->failedDeliveries, $failures);

        ksort($failures);

        return array_values($failures);
    }

    /** {@inheritDoc} */
    public function flush(): void
    {
        if (! $this->hasQueuedMessages) {
            return;
        }

        try {
            retry($this->config->flushRetries, function () {
                $result = $this->producer->flush($this->config->flushTimeoutInMs);

                if ($result !== RD_KAFKA_RESP_ERR_NO_ERROR) {
                    throw CouldNotPublishMessage::withMessage(rd_kafka_err2str($result), $result);
                }
            }, $this->config->flushRetrySleepInMs);
        } catch (CouldNotPublishMessage $exception) {
            $this->dispatcher->dispatch(new CouldNotPublishMessageEvent(
                $exception->getCode(),
                $exception->getMessage(),
                $exception,
                $this->config->getConnectionName(),
            ));

            throw $exception;
        }

        $this->hasQueuedMessages = false;
    }

    /**
     * Set the Kafka Configuration. The delivery report, statistics and error callbacks are set by the producer, to
     * dispatch events, and call the ones registered on the connection. Setting an error callback stops librdkafka
     * from logging errors, so it is only set when there is a callback or a listener for them.
     */
    private function getConf(array $options): Conf
    {
        $callbacks = $this->config->getConfigCallbacks();
        $conf = $this->config->makeConf($options, exceptCallbacks: ['setDrMsgCb', 'setStatsCb', 'setErrorCb']);

        // The callbacks are kept by librdkafka, which PHP can't see, so they hold the producer weakly. Otherwise, the
        // producer and its librdkafka instance would keep each other alive, and a discarded producer would never be freed.
        $producer = WeakReference::create($this);

        // Delivery failures of queued messages are only reported to this callback, so they are dispatched
        // as events, before calling the delivery report callback registered on the connection, if any.
        $conf->setDrMsgCb(static function (KafkaProducer $kafka, Message $message) use ($producer, $callbacks): void {
            $producer->get()?->handleDeliveryReport($message);

            if (isset($callbacks['setDrMsgCb'])) {
                $callbacks['setDrMsgCb']($kafka, $message);
            }
        });

        $conf->setStatsCb(static function (mixed $kafka, string $statistics, int $length) use ($producer, $callbacks): void {
            $producer->get()?->handleStatistics($kafka, $statistics, $length, $callbacks['setStatsCb'] ?? null);
        });

        if (isset($callbacks['setErrorCb']) || $this->dispatcher->hasListeners(KafkaErrorOccurred::class)) {
            $conf->setErrorCb(static function (mixed $kafka, int $error, string $reason) use ($producer, $callbacks): void {
                $producer->get()?->handleError($kafka, $error, $reason, $callbacks['setErrorCb'] ?? null);
            });
        }

        return $conf;
    }

    private function produceMessage(ProducerTopic $topic, ProducerMessage $message): void
    {
        $id = $message->getHeaders()[$this->messageIdKey] ?? null;

        try {
            $topic->producev(
                partition: $message->getPartition(),
                msgflags: RD_KAFKA_MSG_F_BLOCK,
                payload: $message->getBody(),
                key: $message->getKey(),
                headers: $message->getHeaders(),
                // The position of the message, followed by its id when it has one, tells its delivery report which message it is about.
                msg_opaque: $id === null ? (string) $this->producedMessages : "{$this->producedMessages}:{$id}",
            );
        } catch (RdKafkaException $exception) {
            $this->hasFatalError = $this->hasFatalError || $exception->getCode() === RD_KAFKA_RESP_ERR__FATAL;

            throw $exception;
        }

        $this->producedMessages++;

        if ($this->listensTo(MessagePublished::class)) {
            $this->dispatcher->dispatch(new MessagePublished($message, $this->config->getConnectionName()));
        }
    }

    /**
     * Dispatching an event nobody listens to costs more than producing the message, and these events are dispatched
     * for every message, so they are only created and dispatched when they have listeners. Other dispatchers, like
     * the one of Event::fake() or subclasses of the framework's own, receive every event.
     *
     * @param  class-string  $event
     */
    private function listensTo(string $event): bool
    {
        return $this->dispatcher::class !== EventDispatcher::class || $this->dispatcher->hasListeners($event);
    }

    private function handleStatistics(mixed $kafka, string $statistics, int $length, ?callable $callback): void
    {
        if ($callback !== null) {
            $callback($kafka, $statistics, $length);
        }

        $this->dispatcher->dispatch(new StatisticsReported((array) json_decode($statistics, true), $this->config->getConnectionName()));
    }

    private function handleError(mixed $kafka, int $error, string $reason, ?callable $callback): void
    {
        if ($callback !== null) {
            $callback($kafka, $error, $reason);
        }

        $this->dispatcher->dispatch(new KafkaErrorOccurred($error, $reason, $this->config->getConnectionName()));
    }

    private function handleDeliveryReport(Message $message): void
    {
        [$position, $messageIdentifier] = explode(':', (string) $message->opaque, 2) + [1 => null];

        if ($message->err === RD_KAFKA_RESP_ERR_NO_ERROR) {
            if ($this->listensTo(MessageDelivered::class)) {
                $this->dispatcher->dispatch(new MessageDelivered(
                    topic: $message->topic_name,
                    partition: $message->partition,
                    offset: $message->offset,
                    key: $message->key,
                    messageIdentifier: $messageIdentifier,
                    connection: $this->config->getConnectionName(),
                ));
            }

            return;
        }

        $failure = new MessageDeliveryFailed(
            topic: $message->topic_name,
            partition: $message->partition,
            key: $message->key,
            payload: $message->payload,
            headers: $message->headers ?? [],
            errorCode: $message->err,
            error: $message->errstr(),
            messageIdentifier: $messageIdentifier,
            connection: $this->config->getConnectionName(),
        );

        // The failures of messages published in a transaction are not tracked, as committing the transaction
        // fails when one of them is not delivered, and the messages of an aborted transaction fail as well.
        if (! $this->transactionInitialized) {
            $this->failedDeliveries[(int) $position] = $failure;
        }

        $this->dispatcher->dispatch($failure);
    }
}
