<?php declare(strict_types=1);

namespace Junges\Kafka;

use Closure;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;
use Junges\Kafka\Config\ConnectionConfig;
use Junges\Kafka\Consumers\Builder as ConsumerBuilder;
use Junges\Kafka\Contracts\Manager;
use Junges\Kafka\Contracts\Middleware;
use Junges\Kafka\Events\MessageDeliveryFailed;
use Junges\Kafka\Exceptions\MessageNotDelivered;
use Junges\Kafka\Producers\PendingMessage;
use Throwable;

class Factory implements Manager
{
    use Macroable;

    /** @var array<string, Connection> */
    protected array $connections = [];

    /** @var list<Middleware|callable|class-string<Middleware>> */
    protected array $consumerMiddleware = [];

    /** @var list<callable(ConsumerBuilder): mixed> */
    protected array $consumerConfigurationCallbacks = [];

    /**
     * How many messages were queued on each connection when each running consumer handler started. The consumer
     * throws the delivery failures of the messages queued from then on, so they are not reported.
     *
     * @var list<array<string, int>>
     */
    protected array $claimedDeliveries = [];

    /** {@inheritDoc} */
    public function connection(?string $name = null): Connection
    {
        $name ??= $this->getDefaultConnection();

        return $this->connections[$name] ??= $this->makeConnection($this->configuration($name));
    }

    /** {@inheritDoc} */
    public function publish(?string $topic = null): PendingMessage
    {
        return $this->connection()->publish($topic);
    }

    /** {@inheritDoc} */
    public function publishSync(?string $topic = null): PendingMessage
    {
        return $this->connection()->publishSync($topic);
    }

    /** {@inheritDoc} */
    public function consumer(array $topics = [], ?string $groupId = null): ConsumerBuilder
    {
        return $this->connection()->consumer($topics, $groupId);
    }

    /** {@inheritDoc} */
    public function consumerFor(KafkaConsumer|string $consumer): ConsumerBuilder
    {
        if (is_string($consumer)) {
            if (! is_subclass_of($consumer, KafkaConsumer::class)) {
                throw new InvalidArgumentException("The consumer [{$consumer}] must extend [".KafkaConsumer::class.'].');
            }

            $consumer = app($consumer);
        }

        return $consumer->toBuilder($this);
    }

    /** {@inheritDoc} */
    public function consumerMiddleware(array|Middleware|Closure|string $middleware): void
    {
        array_push($this->consumerMiddleware, ...(is_array($middleware) ? $middleware : [$middleware]));
    }

    /**
     * Get the middlewares every consumer goes through.
     *
     * @return list<Middleware|callable|class-string<Middleware>>
     */
    public function getConsumerMiddleware(): array
    {
        return $this->consumerMiddleware;
    }

    /** {@inheritDoc} */
    public function configureConsumersUsing(callable $callback): void
    {
        $this->consumerConfigurationCallbacks[] = $callback;
    }

    /**
     * Get the callbacks that configure every consumer.
     *
     * @return list<callable(ConsumerBuilder): mixed>
     */
    public function getConsumerConfigurationCallbacks(): array
    {
        return $this->consumerConfigurationCallbacks;
    }

    /**
     * Every connection is flushed, even when flushing one of them fails, and the messages Kafka did not deliver are
     * reported, unless a consumer handler that published them throws them, before the first flush error is thrown.
     *
     * {@inheritDoc}
     */
    public function flush(): void
    {
        $exception = null;

        foreach ($this->connections as $connection) {
            try {
                $connection->flush();
            } catch (Throwable $throwable) {
                $exception ??= $throwable;
            }
        }

        $this->reportFailedDeliveries();

        if ($exception !== null) {
            throw $exception;
        }
    }

    /**
     * Report the messages Kafka did not deliver, except the ones published since a running consumer handler started,
     * which the consumer throws instead, as the consumed message fails.
     *
     * @internal
     */
    public function reportFailedDeliveries(): void
    {
        $claimed = $this->claimedDeliveries[0] ?? null;

        foreach ($this->connections as $name => $connection) {
            // Connections created since the handler started only have messages the handler published.
            $until = $claimed === null ? null : $claimed[$name] ?? 0;

            foreach ($connection->pullFailedDeliveries(until: $until) as $failure) {
                report(new MessageNotDelivered($failure));
            }
        }
    }

    /**
     * Claim the delivery failures of the messages queued from now on, until they are released, so they are not
     * reported while a consumer handler that throws them is running, for instance after a job it dispatched
     * synchronously. Returns how many messages were queued on each connection.
     *
     * @internal
     *
     * @return array<string, int>
     */
    public function claimFailedDeliveries(): array
    {
        return $this->claimedDeliveries[] = $this->producedMessages();
    }

    /**
     * Release the last claim of delivery failures.
     *
     * @internal
     */
    public function releaseFailedDeliveries(): void
    {
        array_pop($this->claimedDeliveries);
    }

    /**
     * Get how many messages were queued on each connection used so far.
     *
     * @return array<string, int>
     */
    public function producedMessages(): array
    {
        return array_map(fn (Connection $connection) => $connection->producedMessages(), $this->connections);
    }

    /**
     * Get and forget the delivery failures of the messages queued on every connection after the given number of
     * messages queued on it, as returned by producedMessages(), or of every message when none is given.
     *
     * @internal
     *
     * @param  array<string, int>  $producedMessages
     * @return list<MessageDeliveryFailed>
     */
    public function pullFailedDeliveries(array $producedMessages = []): array
    {
        $failures = [];

        foreach ($this->connections as $name => $connection) {
            $failures = [...$failures, ...$connection->pullFailedDeliveries(from: $producedMessages[$name] ?? 0)];
        }

        return $failures;
    }

    /** {@inheritDoc} */
    public function getDefaultConnection(): string
    {
        return config('kafka.default', 'default');
    }

    protected function configuration(string $name): ConnectionConfig
    {
        $config = config("kafka.connections.{$name}");

        if (! is_array($config)) {
            throw new InvalidArgumentException("The Kafka connection [{$name}] is not configured.");
        }

        return ConnectionConfig::fromArray($name, $config);
    }

    protected function makeConnection(ConnectionConfig $config): Connection
    {
        return new Connection($config, $this->configureConsumer(...));
    }

    /**
     * Apply the global middlewares and configuration callbacks to a consumer. They are applied when each
     * consumer is created, so the ones registered after a connection is resolved are applied as well. The
     * middlewares are added first, so they run before the middlewares of each consumer.
     */
    protected function configureConsumer(ConsumerBuilder $builder): void
    {
        foreach ($this->consumerMiddleware as $middleware) {
            $builder->withMiddleware($middleware);
        }

        foreach ($this->consumerConfigurationCallbacks as $callback) {
            $callback($builder);
        }
    }
}
