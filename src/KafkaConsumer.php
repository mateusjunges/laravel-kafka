<?php declare(strict_types=1);

namespace Junges\Kafka;

use InvalidArgumentException;
use Junges\Kafka\Consumers\Builder;
use Junges\Kafka\Contracts\Consumer;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Contracts\Manager;
use Junges\Kafka\Contracts\Middleware;
use Throwable;

/**
 * A consumer defined as a class, which can be run with "php artisan kafka:consume". Its methods
 * cover the most common options, and the configure() method gives access to the consumer builder
 * for everything else.
 */
abstract class KafkaConsumer
{
    /**
     * Get the topics to consume.
     *
     * @return list<string>
     */
    abstract public function topics(): array;

    /** Handle a consumed message. */
    abstract public function handle(ConsumerMessage $message, Consumer $consumer): void;

    /**
     * Called when a message is handled as failed, once its retries are used, before it is sent to the dead
     * letter queue, skipped, or stops the consumer. It can't change what happens to the message.
     */
    public function failed(ConsumerMessage $message, Throwable $exception): void
    {
        //
    }

    /** Get the name of the consumer, which identifies it in events and when restarting it. */
    public function name(): string
    {
        return static::class;
    }

    /** Get the connection to consume from, or null to use the default connection. */
    public function connection(): ?string
    {
        return null;
    }

    /** Get the consumer group, or null to use the group of the connection. */
    public function group(): ?string
    {
        return null;
    }

    /**
     * Get how many times a message may be handled before it is handled as failed, including the first attempt,
     * like the $tries of a queued job. Unlike a job, it must be at least 1, as a message that is retried forever
     * blocks its partition. The attempt number is available through the getAttempts() method of the message.
     */
    public function tries(): int
    {
        return 1;
    }

    /**
     * Get how many seconds to wait before retrying a failed message, like the backoff of a queued job. An array sets
     * the time to wait before each retry in order, like [1, 5, 10], and its last value is used for the other retries.
     *
     * @return int|list<int>
     */
    public function backoff(): int|array
    {
        return 0;
    }

    /** Get the topic failed messages are sent to, or null to not use a dead letter queue. */
    public function dlq(): ?string
    {
        return null;
    }

    /** Determine if a failed message is skipped when there is no dead letter queue, instead of stopping the consumer. */
    public function shouldSkipFailedMessage(Throwable $exception): bool
    {
        return false;
    }

    /**
     * Get the middlewares the messages go through before being handled.
     *
     * @return list<Middleware|callable|class-string<Middleware>>
     */
    public function middleware(): array
    {
        return [];
    }

    /** Customize the consumer builder, for anything not covered by the other methods of this class. */
    public function configure(Builder $builder): Builder
    {
        return $builder;
    }

    /** Create the builder of this consumer. */
    public function toBuilder(Manager $manager): Builder
    {
        $builder = $manager->connection($this->connection())
            ->consumer($this->topics(), $this->group())
            ->withName($this->name())
            ->withHandler($this->handle(...))
            ->onMessageFailed($this->failed(...))
            ->retryFailedMessages($this->failedMessageRetries(), $this->backoffInMilliseconds())
            ->skipFailedMessages($this->shouldSkipFailedMessage(...));

        foreach ($this->middleware() as $middleware) {
            $builder->withMiddleware($middleware);
        }

        $dlq = $this->dlqTopic();

        if ($dlq !== null) {
            $builder->withDlq($dlq);
        }

        return $this->configure($builder);
    }

    /** @throws InvalidArgumentException */
    private function failedMessageRetries(): int
    {
        $tries = $this->tries();

        if ($tries < 1) {
            throw new InvalidArgumentException('The ['.static::class."] consumer must try each message at least once, [{$tries}] given. Messages can't be retried forever, as they block their partition.");
        }

        return $tries - 1;
    }

    /** @throws InvalidArgumentException */
    private function dlqTopic(): ?string
    {
        $dlq = $this->dlq();

        if ($dlq !== null && blank($dlq)) {
            throw new InvalidArgumentException('The dead letter queue of the ['.static::class.'] consumer must be a topic name, or null to not use one.');
        }

        return $dlq;
    }

    /** @return int|list<int> */
    private function backoffInMilliseconds(): int|array
    {
        $backoff = $this->backoff();

        foreach ((array) $backoff as $seconds) {
            if (! is_int($seconds) || $seconds < 0) {
                throw new InvalidArgumentException('The backoff of the ['.static::class.'] consumer must be made of non negative whole numbers of seconds, ['.var_export($seconds, true).'] given.');
            }
        }

        return is_array($backoff) ? array_map(fn (int $seconds) => $seconds * 1000, $backoff) : $backoff * 1000;
    }
}
