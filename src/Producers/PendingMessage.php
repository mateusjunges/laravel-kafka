<?php declare(strict_types=1);

namespace Junges\Kafka\Producers;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Foundation\Application;
use Illuminate\Support\Traits\Conditionable;
use Junges\Kafka\Connection;
use Junges\Kafka\Contracts\MessageSerializer;
use Junges\Kafka\Contracts\ProducerMessage;
use Junges\Kafka\Message\Message;
use LogicException;
use WeakMap;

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

    /** @var WeakMap<Container, Closure(): bool>|null */
    private static ?WeakMap $defaultMessageChecks = null;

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
     * Changes are applied to the message right away, so a message shared by the container, like a singleton, is
     * copied instead of changed.
     */
    private static function newMessage(): ProducerMessage
    {
        $container = Container::getInstance();

        if (self::createsDefaultMessage($container)) {
            return new Message;
        }

        return clone $container->make(ProducerMessage::class);
    }

    /**
     * Resolving the message from the container costs more than publishing it, so the message is created directly
     * when the container would return a new Message anyway: the contract keeps the binding of the package, and has
     * no instance, alias, extender, deferred provider or resolving callback, for it or any type a Message is.
     */
    private static function createsDefaultMessage(Container $container): bool
    {
        self::$defaultMessageChecks ??= new WeakMap;

        return (self::$defaultMessageChecks[$container] ??= self::defaultMessageCheck($container))();
    }

    /**
     * The check reads the bindings and callbacks of the container, so it is bound to it, once per container, as
     * it runs for every message published.
     *
     * @return Closure(): bool
     */
    private static function defaultMessageCheck(Container $container): Closure
    {
        $binding = self::defaultMessageBinding();
        $types = [ProducerMessage::class, Message::class, ...class_parents(Message::class), ...class_implements(Message::class)];
        $deferred = $container instanceof Application;

        return Closure::bind(function () use ($binding, $types, $deferred): bool {
            if (($this->bindings[ProducerMessage::class]['concrete'] ?? null) !== $binding
                || ($this->bindings[ProducerMessage::class]['shared'] ?? false)
                || isset($this->instances[ProducerMessage::class])
                || isset($this->aliases[ProducerMessage::class])
                || ($deferred && isset($this->deferredServices[ProducerMessage::class]))
                || $this->globalBeforeResolvingCallbacks !== []
                || $this->globalResolvingCallbacks !== []
                || $this->globalAfterResolvingCallbacks !== []) {
                return false;
            }

            foreach ($types as $type) {
                if (isset($this->extenders[$type]) || isset($this->beforeResolvingCallbacks[$type])
                    || isset($this->resolvingCallbacks[$type]) || isset($this->afterResolvingCallbacks[$type])) {
                    return false;
                }
            }

            return true;
        }, $container, $container::class);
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
