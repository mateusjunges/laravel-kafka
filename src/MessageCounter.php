<?php declare(strict_types=1);

namespace Junges\Kafka;

class MessageCounter
{
    private int $messageCount = 0;

    /** @param  int|null  $maxMessages  The number of messages after which the consumer stops, or null to never stop. */
    public function __construct(private readonly ?int $maxMessages) {}

    public function add(): self
    {
        $this->messageCount++;

        return $this;
    }

    public function reset(): self
    {
        $this->messageCount = 0;

        return $this;
    }

    public function messagesCounted(): int
    {
        return $this->messageCount;
    }

    public function maxMessagesLimitReached(): bool
    {
        return $this->maxMessages !== null && $this->messageCount >= $this->maxMessages;
    }
}
