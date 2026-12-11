<?php declare(strict_types=1);

namespace Junges\Kafka\Support\Testing\Fakes;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Str;
use Junges\Kafka\AbstractMessage;
use Junges\Kafka\Concerns\ProcessesMessages;
use Junges\Kafka\Config\Config;
use Junges\Kafka\Consumers\DeadLetterHeaders;
use Junges\Kafka\Consumers\StopReason;
use Junges\Kafka\Contracts\Consumer;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Contracts\Producer;
use Junges\Kafka\Contracts\ProducerMessage;
use Junges\Kafka\Events\ConsumerStarting;
use Junges\Kafka\Events\ConsumerStopped;
use Junges\Kafka\Events\ConsumingMessage;
use Junges\Kafka\Events\MessageSentToDlq;
use Junges\Kafka\MessageCounter;
use RdKafka\Message;
use Throwable;

class ConsumerFake implements Consumer
{
    use ProcessesMessages;

    private readonly MessageCounter $messageCounter;

    private bool $stopRequested = false;

    private ?StopReason $stopReason = null;

    private readonly Dispatcher $dispatcher;

    /** @var ConsumerMessage[] */
    private readonly array $messages;

    /** @param ConsumerMessage[] $messages */
    public function __construct(
        private readonly Config $config,
        array $messages = [],
        private readonly ?Producer $deadLetterQueueProducer = null,
    ) {
        $this->messages = array_map($this->withMessageIdentifier(...), $messages);
        $this->messageCounter = new MessageCounter($config->getMaxMessages());
        $this->dispatcher = app(Dispatcher::class);
    }

    /**
     * Consume the messages given to the fake, in order. Once there are no messages left, the faked consumer
     * stops as if it had no messages left in its partitions.
     */
    public function consume(): void
    {
        $this->cancelStopConsume();
        $this->messageCounter->reset();

        $exception = null;

        try {
            $this->dispatcher->dispatch(new ConsumerStarting($this));

            $this->doConsume();

            $this->stopReason ??= $this->maxMessagesLimitReached() ? StopReason::MessageLimit : StopReason::Empty;

            $this->config->getWhenStopConsumingCallback()?->__invoke();
        } catch (Throwable $throwable) {
            $exception = $throwable;

            throw $throwable;
        } finally {
            $this->dispatcher->dispatch(new ConsumerStopped(
                $this,
                $exception instanceof Throwable ? StopReason::Failed : $this->stopReason,
                $exception,
            ));
        }
    }

    /** {@inheritdoc} */
    public function stopConsuming(): void
    {
        $this->stopRequested = true;
        $this->stopReason ??= StopReason::Requested;
    }

    /** Will cancel the stopConsume request initiated by calling the stopConsume method */
    public function cancelStopConsume(): void
    {
        $this->stopRequested = false;
        $this->stopReason = null;
    }

    /** Count the number of messages handled since consume() was last called. */
    public function consumedMessagesCount(): int
    {
        return $this->messageCounter->messagesCounted();
    }

    /** {@inheritdoc} */
    public function commit(ConsumerMessage|Message|array|null $messageOrOffsets = null): void
    {
        //
    }

    /** {@inheritdoc} */
    public function commitAsync(ConsumerMessage|Message|array|null $messageOrOffsets = null): void
    {
        //
    }

    /** Get the current partition assignment for this consumer */
    public function getAssignedPartitions(): array
    {
        return [];
    }

    /** Faked consumers have no partitions to pause. */
    public function pause(?array $partitions = null): void
    {
        //
    }

    /** Faked consumers have no partitions to resume. */
    public function resume(?array $partitions = null): void
    {
        //
    }

    /** {@inheritdoc} */
    public function getName(): string
    {
        return $this->config->getName();
    }

    /** {@inheritdoc} */
    public function getConnectionName(): string
    {
        return $this->config->getConnectionName();
    }

    /** {@inheritdoc} */
    public function getGroupId(): ?string
    {
        return $this->config->getGroupId();
    }

    /** {@inheritdoc} */
    public function getTopics(): array
    {
        return $this->config->getTopics();
    }

    private function doConsume(): void
    {
        foreach ($this->messages as $message) {
            if ($this->shouldStopConsuming()) {
                break;
            }

            $this->handleMessage($message);
        }
    }

    /** Determine if the max message limit is reached. */
    private function maxMessagesLimitReached(): bool
    {
        return $this->messageCounter->maxMessagesLimitReached();
    }

    /** Return if the consumer should stop consuming messages. */
    private function shouldStopConsuming(): bool
    {
        return $this->maxMessagesLimitReached() || $this->stopRequested;
    }

    private function handleMessage(ConsumerMessage $message): void
    {
        foreach ($this->config->getBeforeConsumingCallbacks() as $callback) {
            $callback($this);
        }

        $this->messageCounter->add();

        $this->dispatcher->dispatch(new ConsumingMessage($message, $this));

        $this->processMessage($message);

        foreach ($this->config->getAfterConsumingCallbacks() as $callback) {
            $callback($this);
        }
    }

    /** Like a real consumer, give the message an id when it has none, so handlers can rely on it. */
    private function withMessageIdentifier(ConsumerMessage $message): ConsumerMessage
    {
        $idKey = AbstractMessage::messageIdKey();

        if (array_key_exists($idKey, $message->getHeaders())) {
            return $message;
        }

        return $message->withHeaders([...$message->getHeaders(), $idKey => Str::uuid()->toString()]);
    }

    /**
     * Publish a failed message to the dead letter queue through the faked producer, so it is recorded
     * like any published message, with the body, key and headers of the consumed message, and the
     * headers a real consumer adds. Faked connections always give the consumer that producer; a
     * consumer created without one, directly in a test, only dispatches the event.
     */
    private function sendToDeadLetterQueue(ConsumerMessage $message, Throwable $throwable, ?Message $kafkaMessage): void
    {
        $body = $message->getBody();
        $key = $message->getKey();
        $headers = DeadLetterHeaders::for($message, $throwable, $message->getHeaders(), $this->config->getGroupId());

        $this->deadLetterQueueProducer?->produceSync(
            app(ProducerMessage::class)
                ->onTopic($this->config->getDlq())
                ->withBody($body)
                ->withKey($key)
                ->withHeaders($headers)
        );

        $this->dispatcher->dispatch(new MessageSentToDlq(
            $message,
            $throwable,
            $this->config->getDlq(),
            is_string($body) || $body === null ? $body : json_encode($body),
            is_string($key) || $key === null ? $key : (string) $key,
            $headers,
            $this,
        ));
    }
}
