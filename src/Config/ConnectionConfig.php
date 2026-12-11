<?php declare(strict_types=1);

namespace Junges\Kafka\Config;

use InvalidArgumentException;

final readonly class ConnectionConfig
{
    /**
     * @param  array<string, mixed>  $options  librdkafka options applied to both producers and consumers.
     * @param  array<string, mixed>  $producerOptions  librdkafka options applied only to producers.
     * @param  array<string, mixed>  $consumerOptions  librdkafka options applied only to consumers.
     * @param  array<string, callable>  $callbacks  librdkafka configuration callbacks, keyed by the \RdKafka\Conf setter name.
     * @param  class-string<\Junges\Kafka\Contracts\MessageSerializer>|null  $serializer  The serializer of the producer, instead of the default one.
     * @param  class-string<\Junges\Kafka\Contracts\MessageDeserializer>|null  $deserializer  The deserializer of consumers, instead of the default one.
     */
    public function __construct(
        public string $name,
        public string $brokers,
        public ?string $securityProtocol = null,
        public ?Sasl $sasl = null,
        public array $options = [],
        public array $producerOptions = [],
        public array $consumerOptions = [],
        public ?string $groupId = null,
        public bool $autoCommit = true,
        public int $consumerTimeoutInMs = 2000,
        public int $flushTimeoutInMs = 1000,
        public int $flushRetries = 10,
        public int $flushRetrySleepInMs = 100,
        public int $transactionTimeoutInMs = 30000,
        public array $callbacks = [],
        public ?string $serializer = null,
        public ?string $deserializer = null,
    ) {
        if ($transactionTimeoutInMs < 1) {
            throw new InvalidArgumentException("The transaction timeout of the Kafka connection [{$name}] must be at least 1 millisecond, [{$transactionTimeoutInMs}] given.");
        }
    }

    /** Create the connection configuration from a "kafka.connections.*" config array. */
    public static function fromArray(string $name, array $config): self
    {
        if (blank($config['brokers'] ?? null)) {
            throw new InvalidArgumentException("The Kafka connection [{$name}] does not have any brokers configured.");
        }

        $sasl = self::makeSasl($config['sasl'] ?? []);

        // With SASL credentials, the SASL protocol matching the configured encryption is used.
        $securityProtocol = $sasl instanceof Sasl
            ? SecurityProtocol::forSasl($config['security_protocol'] ?? null)->value
            : $config['security_protocol'] ?? null;
        $producer = $config['producer'] ?? [];
        $consumer = $config['consumer'] ?? [];

        return new self(
            name: $name,
            brokers: (string) $config['brokers'],
            securityProtocol: $securityProtocol,
            sasl: $sasl,
            options: $config['options'] ?? [],
            producerOptions: $producer['options'] ?? [],
            consumerOptions: $consumer['options'] ?? [],
            groupId: $consumer['group_id'] ?? null,
            autoCommit: filter_var($consumer['auto_commit'] ?? true, FILTER_VALIDATE_BOOL),
            consumerTimeoutInMs: (int) ($consumer['timeout_ms'] ?? 2000),
            flushTimeoutInMs: (int) ($producer['flush_timeout_ms'] ?? 1000),
            flushRetries: (int) ($producer['flush_retries'] ?? 10),
            flushRetrySleepInMs: (int) ($producer['flush_retry_sleep_ms'] ?? 100),
            transactionTimeoutInMs: filled($producer['transaction_timeout_ms'] ?? null) ? (int) $producer['transaction_timeout_ms'] : 30000,
            serializer: $producer['serializer'] ?? null,
            deserializer: $consumer['deserializer'] ?? null,
        );
    }

    /** Whether the producer of this connection has a transactional id, so it only publishes messages inside transactions. */
    public function isTransactional(): bool
    {
        return filled([...$this->options, ...$this->producerOptions]['transactional.id'] ?? null);
    }

    /** Return a copy of this configuration using the given librdkafka configuration callbacks. */
    public function withCallbacks(array $callbacks): self
    {
        return new self(...[...get_object_vars($this), 'callbacks' => $callbacks]);
    }

    private static function makeSasl(array $sasl): ?Sasl
    {
        if (blank($sasl['username'] ?? null)) {
            return null;
        }

        return new Sasl(
            username: (string) $sasl['username'],
            password: (string) ($sasl['password'] ?? ''),
            mechanism: (string) ($sasl['mechanism'] ?? $sasl['mechanisms'] ?? 'PLAIN'),
        );
    }
}
