<?php declare(strict_types=1);

namespace Junges\Kafka\Producers;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Support\Traits\Conditionable;
use Junges\Kafka\Connection;
use Junges\Kafka\Contracts\MessageSerializer;
use Junges\Kafka\Contracts\ProducerMessage;
use Junges\Kafka\Message\Message;
use LogicException;

/**
 * Builds a message to publish. Changes are recorded, so they are kept when the message is replaced with withMessage(),
 * whether they were made before or after: once a message is given, they are applied, in order, to a copy of it when
 * it is sent. Until then, they are applied right away to the message the pending message created.
 */
class PendingMessage
{
    use Conditionable;

    private ProducerMessage $message;

    /** @var list<Closure(ProducerMessage): mixed> */
    private array $changes = [];

    private ?MessageSerializer $serializer = null;

    /** Whether the message was created by this pending message, rather than given to withMessage(). */
    private bool $ownsMessage = true;

    private static ?Closure $defaultMessageBinding = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly ?string $topic = null,
        private readonly bool $sync = false,
    ) {
        $this->message = self::newMessage();
    }

    /**
     * The binding of the ProducerMessage contract registered by the package.
     *
     * @internal
     */
    public static function defaultMessageBinding(): Closure
    {
        return self::$defaultMessageBinding ??= static fn (): ProducerMessage => new Message;
    }

    /** Set the topic the message is published to. */
    public function onTopic(string $topic): self
    {
        return $this->change(fn (ProducerMessage $message) => $message->onTopic($topic));
    }

    /** Set the message key. */
    public function withKey(mixed $key): self
    {
        return $this->change(fn (ProducerMessage $message) => $message->withKey($key));
    }

    /** Set the message body. */
    public function withBody(mixed $body): self
    {
        return $this->change(fn (ProducerMessage $message) => $message->withBody($body));
    }

    /** Set the message headers. */
    public function withHeaders(array $headers = []): self
    {
        return $this->change(fn (ProducerMessage $message) => $message->withHeaders($headers));
    }

    /** Set a single message header. */
    public function withHeader(string $key, string|int|float $value): self
    {
        return $this->change(fn (ProducerMessage $message) => $message->withHeader($key, $value));
    }

    /** Use the given message, applying the changes made through this pending message to it. */
    public function withMessage(ProducerMessage $message): self
    {
        $this->message = $message;
        $this->ownsMessage = false;

        return $this;
    }

    /** Serialize this message using the given serializer instead of the default one. */
    public function usingSerializer(MessageSerializer $serializer): self
    {
        $this->serializer = $serializer;

        return $this;
    }

    /** Get the message that is published, with every change applied. */
    public function getMessage(): ProducerMessage
    {
        $message = clone $this->message;

        if (! $this->ownsMessage) {
            foreach ($this->changes as $change) {
                $change($message);
            }
        }

        // The topic given to publish() is used when the message has no topic of its own.
        if (blank($message->getTopicName()) && $this->topic !== null) {
            $message->onTopic($this->topic);
        }

        return $message;
    }

    /**
     * Send the message. Asynchronous messages are queued on the connection's producer
     * and delivered in the background, synchronous ones are flushed right away.
     *
     * @throws \Junges\Kafka\Exceptions\CouldNotPublishMessage
     */
    public function send(): void
    {
        $message = $this->getMessage();

        if (blank($message->getTopicName())) {
            throw new LogicException('The message can not be published without a topic. Use the onTopic() method to set one.');
        }

        $producer = $this->connection->producer();

        if ($this->sync) {
            $producer->produceSync($message, $this->serializer);
        } else {
            $producer->produce($message, $this->serializer);
        }
    }

    /**
     * Resolving the message from the container costs more than publishing it, so while the contract is bound to
     * the package's own binding, the message is created directly. Applications binding their own message class
     * still get it.
     */
    private static function newMessage(): ProducerMessage
    {
        $container = Container::getInstance();

        if (($container->getBindings()[ProducerMessage::class]['concrete'] ?? null) === self::defaultMessageBinding()
            && ! $container->isShared(ProducerMessage::class)) {
            return new Message;
        }

        return $container->make(ProducerMessage::class);
    }

    private function change(Closure $change): self
    {
        $this->changes[] = $change;

        if ($this->ownsMessage) {
            $change($this->message);
        }

        return $this;
    }
}
