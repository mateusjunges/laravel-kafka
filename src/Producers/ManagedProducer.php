<?php declare(strict_types=1);

namespace Junges\Kafka\Producers;

use Junges\Kafka\Contracts\Producer as ProducerContract;
use Junges\Kafka\Events\MessageDeliveryFailed;

/**
 * The parts of a producer the connections rely on to track delivery failures and replace broken producers. Producers
 * that only implement the Producer contract still work, without those features.
 *
 * @internal
 */
interface ManagedProducer extends ProducerContract
{
    /** Get how many messages were queued on this producer, to check later whether the messages queued from then on were delivered. */
    public function producedMessages(): int;

    /**
     * Get and forget the delivery failures of the messages queued between the given positions, so each one is thrown or
     * reported once. Messages published in a transaction are not tracked, as committing the transaction fails instead.
     *
     * @return list<MessageDeliveryFailed>
     */
    public function pullFailedDeliveries(int $from = 0, ?int $until = null): array;

    /** Whether the producer hit a fatal error, after which librdkafka can't use it anymore. */
    public function hasFatalError(): bool;
}
