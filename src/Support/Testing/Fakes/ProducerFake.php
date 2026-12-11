<?php declare(strict_types=1);

namespace Junges\Kafka\Support\Testing\Fakes;

use Closure;
use Junges\Kafka\Contracts\MessageSerializer;
use Junges\Kafka\Contracts\Producer;
use Junges\Kafka\Contracts\ProducerMessage;
use Junges\Kafka\Exceptions\Transactions\TransactionRequired;

class ProducerFake implements Producer
{
    private ?Closure $produceCallback = null;

    private bool $inTransaction = false;

    /** Like a real producer, a producer with a transactional id only publishes messages inside a transaction. */
    public function __construct(
        private readonly string $connection = 'default',
        private readonly bool $transactional = false,
    ) {}

    public function withProduceCallback(callable $callback): self
    {
        $this->produceCallback = $callback(...);

        return $this;
    }

    public function produce(ProducerMessage $message, ?MessageSerializer $serializer = null): void
    {
        if ($this->transactional && ! $this->inTransaction) {
            throw TransactionRequired::forConnection($this->connection);
        }

        if ($this->produceCallback !== null) {
            ($this->produceCallback)($message);
        }
    }

    public function produceSync(ProducerMessage $message, ?MessageSerializer $serializer = null): void
    {
        $this->produce($message, $serializer);
    }

    public function producedMessages(): int
    {
        return 0;
    }

    public function pullFailedDeliveries(int $from = 0, ?int $until = null): array
    {
        return [];
    }

    public function flush(): void {}

    public function hasFatalError(): bool
    {
        return false;
    }

    public function beginTransaction(?int $timeoutInMilliseconds = null): void
    {
        $this->inTransaction = true;
    }

    public function abortTransaction(?int $timeoutInMilliseconds = null): void
    {
        $this->inTransaction = false;
    }

    public function commitTransaction(?int $timeoutInMilliseconds = null): void
    {
        $this->inTransaction = false;
    }
}
