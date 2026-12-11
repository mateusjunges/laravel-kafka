<?php declare(strict_types=1);

namespace Junges\Kafka;

use Closure;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Traits\Macroable;
use InvalidArgumentException;
use Junges\Kafka\Config\ConnectionConfig;
use Junges\Kafka\Consumers\Builder as ConsumerBuilder;
use Junges\Kafka\Consumers\MessageHandler;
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
     * How many messages were queued on each connection when each running consumer handler started. The consumer throws
     * the failures of the messages queued from then on, so they are not reported.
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
    public function consumerMiddleware(array|Middleware|callable|string $middleware): void
    {
        array_push($this->consumerMiddleware, ...MessageHandler::middlewareList($middleware));
    }

    /**
     * Get the middlewares every consumer goes through.
     *
     * @internal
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
     * @internal
     *
     * @return list<callable(ConsumerBuilder): mixed>
     */
    public function getConsumerConfigurationCallbacks(): array
    {
        return $this->consumerConfigurationCallbacks;
    }

    /**
     * Every connection is flushed even when one of them fails, and undelivered messages are reported before the first
     * flush error is thrown.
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
     * Messages published since a running consumer handler started are skipped, as the consumer throws their failures.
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
     * Keep the failures of the messages queued from now on from being reported until released, for instance when a job
     * dispatched synchronously by a consumer handler flushes the producers.
     *
     * @internal
     *
     * @return array<string, int>
     */
    public function claimFailedDeliveries(): array
    {
        return $this->claimedDeliveries[] = $this->producedMessages();
    }

    /** @internal */
    public function releaseFailedDeliveries(): void
    {
        array_pop($this->claimedDeliveries);
    }

    /**
     * Get and forget the delivery failures of the messages queued on each connection after the given positions.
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

    /**
     * The callback receives the default connection.
     *
     * {@inheritDoc}
     */
    public function transaction(Closure $callback, int $attempts = 3): mixed
    {
        return $this->connection()->transaction($callback, $attempts);
    }

    /** {@inheritDoc} */
    public function lag(string $groupId, array $topics, int $timeoutInMs = 10000): array
    {
        return $this->connection()->lag($groupId, $topics, $timeoutInMs);
    }

    /** {@inheritDoc} */
    public function getDefaultConnection(): string
    {
        // Read for every message published, so straight from the configuration items, which is much cheaper than config().
        return Config::getFacadeRoot()?->all()['kafka']['default'] ?? 'default';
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

    /**
     * Get how many messages were queued on each connection used so far.
     *
     * @return array<string, int>
     */
    private function producedMessages(): array
    {
        return array_map(fn (Connection $connection) => $connection->producedMessages(), $this->connections);
    }
}
