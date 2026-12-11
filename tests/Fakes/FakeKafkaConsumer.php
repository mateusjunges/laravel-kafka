<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Fakes;

use Closure;
use Junges\Kafka\Consumers\Builder;
use Junges\Kafka\Contracts\Consumer;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\KafkaConsumer;
use RuntimeException;
use Throwable;

final class FakeKafkaConsumer extends KafkaConsumer
{
    /** @var list<ConsumerMessage> */
    public array $handled = [];

    /** @var list<string> */
    public array $middlewareCalls = [];

    public bool $configured = false;

    /** @param array<string, mixed> $options Overrides the values returned by the configuration methods. */
    public function __construct(private readonly array $options = []) {}

    public function topics(): array
    {
        return ['orders'];
    }

    public function connection(): ?string
    {
        return $this->options['connection'] ?? null;
    }

    public function group(): ?string
    {
        return $this->options['group'] ?? null;
    }

    public function tries(): int
    {
        return $this->options['tries'] ?? parent::tries();
    }

    public function backoff(): int|array
    {
        return $this->options['backoff'] ?? 0;
    }

    public function dlq(): string|true|null
    {
        return $this->options['dlq'] ?? null;
    }

    public function shouldSkipFailedMessage(Throwable $exception): bool
    {
        $skip = $this->options['skipFailedMessages'] ?? false;

        return $skip instanceof Closure ? $skip($exception) : $skip;
    }

    public function handle(ConsumerMessage $message, Consumer $consumer): void
    {
        $this->handled[] = $message;

        if (in_array($message->getOffset(), $this->options['failingOffsets'] ?? [], true)) {
            throw new RuntimeException("The message at offset [{$message->getOffset()}] failed.");
        }
    }

    public function middleware(): array
    {
        return [
            function (ConsumerMessage $message, callable $next) {
                $this->middlewareCalls[] = 'middleware';

                return $next($message);
            },
        ];
    }

    public function configure(Builder $builder): Builder
    {
        $this->configured = true;

        $builder->withOption('max.poll.interval.ms', 600000);

        return isset($this->options['configure']) ? $this->options['configure']($builder) : $builder;
    }
}
