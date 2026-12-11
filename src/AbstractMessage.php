<?php declare(strict_types=1);

namespace Junges\Kafka;

use Illuminate\Support\Facades\Config;
use Junges\Kafka\Contracts\KafkaMessage;
use Junges\Kafka\Exceptions\MessageIdNotSet;

abstract class AbstractMessage implements KafkaMessage
{
    protected array $headers;

    public function __construct(
        protected ?string $topicName = null,
        protected ?int $partition = RD_KAFKA_PARTITION_UA,
        ?array $headers = [],
        protected mixed $body = [],
        protected mixed $key = null,
    ) {
        $this->headers = $headers ?? [];
    }

    /**
     * The header holding the message id. Messages are created for every message published, so the key is read
     * straight from the configuration items, which costs a fraction of a config() call, while still seeing the
     * changes made to the configuration at runtime.
     *
     * @internal
     */
    public static function messageIdKey(): string
    {
        return Config::getFacadeRoot()?->all()['kafka']['message_id_key'] ?? 'laravel-kafka::message-id';
    }

    public function getTopicName(): ?string
    {
        return $this->topicName;
    }

    public function getPartition(): ?int
    {
        return $this->partition;
    }

    public function getBody(): mixed
    {
        return $this->body;
    }

    public function getHeaders(): array
    {
        return $this->headers;
    }

    public function getKey(): mixed
    {
        return $this->key;
    }

    /** @throws MessageIdNotSet */
    public function getMessageIdentifier(): string
    {
        $identifier = $this->getHeaders()[static::messageIdKey()] ?? null;

        if (! is_string($identifier)) {
            throw new MessageIdNotSet;
        }

        return $identifier;
    }
}
