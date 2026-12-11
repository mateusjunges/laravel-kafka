<?php declare(strict_types=1);

namespace Junges\Kafka\Support\Testing\Fakes;

use Closure;
use Junges\Kafka\Config\ConnectionConfig;
use Junges\Kafka\Connection;
use Junges\Kafka\Contracts\Producer;

class FakeConnection extends Connection
{
    /**
     * @param  Closure(\Junges\Kafka\Contracts\ProducerMessage): void  $recordPublishedMessage
     * @param  Closure(): array<int, \Junges\Kafka\Contracts\ConsumerMessage>  $messagesToConsume
     */
    public function __construct(
        ConnectionConfig $config,
        private readonly Closure $recordPublishedMessage,
        private readonly Closure $messagesToConsume,
        ?Closure $configureConsumer = null,
    ) {
        parent::__construct($config, $configureConsumer);
    }

    /** Faked connections don't connect to Kafka, so consumer groups have no lag. */
    public function lag(string $groupId, array $topics, int $timeoutInMs = 10000): array
    {
        return [];
    }

    protected function newConsumerBuilder(array $topics, ?string $groupId): BuilderFake
    {
        return BuilderFake::create($this->getConfig(), $topics, $groupId)
            ->setMessages(($this->messagesToConsume)())
            // Like the real one, the dead letter queue producer is never transactional.
            ->setDeadLetterQueueProducer((new ProducerFake($this->getName()))->withProduceCallback($this->recordPublishedMessage));
    }

    protected function makeProducer(): Producer
    {
        return (new ProducerFake($this->getName(), $this->getConfig()->isTransactional()))
            ->withProduceCallback($this->recordPublishedMessage);
    }
}
