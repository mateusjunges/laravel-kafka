<?php declare(strict_types=1);

namespace Junges\Kafka\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\InteractsWithTime;
use Junges\Kafka\Console\Commands\Concerns\ResolvesConsumerClasses;
use Junges\Kafka\Consumers\Builder;
use Junges\Kafka\Contracts\Consumer;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Contracts\Manager;
use Junges\Kafka\Events\ConsumerStopped;
use Junges\Kafka\Events\MessageConsumed;
use Junges\Kafka\Events\MessageSentToDLQ;
use Junges\Kafka\Events\MessageSkipped;
use Junges\Kafka\Events\RetryingMessage;
use Junges\Kafka\Events\StartedConsumingMessage;
use Junges\Kafka\KafkaConsumer;
use Symfony\Component\Console\Command\Command as SymfonyCommand;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Terminal;
use Throwable;

class ConsumerCommand extends Command
{
    use InteractsWithTime;
    use ResolvesConsumerClasses;

    /** @var string */
    protected $signature = 'kafka:consume
            {consumer : The consumer class, either its fully qualified name or its name in the App\Kafka\Consumers namespace}
            {--max-messages= : Stop after handling the given number of messages}
            {--max-time= : Stop after the given number of seconds}
            {--stop-when-empty : Stop once there are no messages left in the assigned partitions}';

    /** @var string */
    protected $description = 'Consume Kafka messages using a consumer class.';

    /** The message being handled, and when its handling started. */
    private ?ConsumerMessage $currentMessage = null;

    private float $currentMessageStartedAt = 0;

    public function handle(Manager $kafka): int
    {
        $class = $this->resolveConsumerClass($this->argument('consumer'));

        if ($class === null) {
            $this->components->error("The consumer [{$this->argument('consumer')}] does not exist or does not extend [".KafkaConsumer::class.'].');

            return SymfonyCommand::FAILURE;
        }

        $consumer = $kafka->consumerFor($class)
            ->when($this->option('max-messages'), fn (Builder $builder, string $maxMessages) => $builder->stopAfterMessages((int) $maxMessages))
            ->when($this->option('max-time'), fn (Builder $builder, string $maxTime) => $builder->stopAfterSeconds((int) $maxTime))
            ->when($this->option('stop-when-empty'), fn (Builder $builder) => $builder->stopWhenEmpty())
            ->build();

        $this->listenForEvents($consumer);

        if (! $this->outputIsQuiet()) {
            $this->components->info(sprintf(
                'Consuming [%s] on the [%s] connection as the [%s] group.',
                implode(', ', $consumer->getTopics()),
                $consumer->getConnectionName(),
                $consumer->getGroupId(),
            ));
        }

        try {
            $consumer->consume();
        } catch (Throwable $exception) {
            report($exception);

            $this->components->error($exception->getMessage());

            return SymfonyCommand::FAILURE;
        }

        return SymfonyCommand::SUCCESS;
    }

    /** Events of other consumers, like the ones a handler runs, are ignored. */
    private function listenForEvents(Consumer $consumer): void
    {
        $listen = function (string $event, callable $callback) use ($consumer): void {
            $this->laravel['events']->listen($event, function (object $event) use ($consumer, $callback): void {
                if ($event->consumer === $consumer && ! $this->outputIsQuiet()) {
                    $callback($event);
                }
            });
        };

        $listen(StartedConsumingMessage::class, function (StartedConsumingMessage $event): void {
            $this->currentMessage = $event->message;
            $this->currentMessageStartedAt = microtime(true);
        });

        $listen(RetryingMessage::class, fn (RetryingMessage $event) => $this->writeMessageStatus($event->message, 'RETRY', 'yellow'));
        $listen(MessageConsumed::class, fn (MessageConsumed $event) => $this->writeMessageStatus($event->message, 'DONE', 'green', finished: true));
        $listen(MessageSentToDLQ::class, fn (MessageSentToDLQ $event) => $this->writeMessageStatus($event->message, 'DLQ', 'yellow', finished: true));
        $listen(MessageSkipped::class, fn (MessageSkipped $event) => $this->writeMessageStatus($event->message, 'SKIPPED', 'yellow', finished: true));

        $listen(ConsumerStopped::class, function (ConsumerStopped $event): void {
            if ($this->currentMessage !== null) {
                $this->writeMessageStatus($this->currentMessage, 'FAIL', 'red', finished: true);
            }

            $this->output->writeln(sprintf(
                '  <fg=gray>%s</> Consumer <fg=yellow;options=bold>STOPPED</> <fg=gray>%s</>',
                Date::now()->format('Y-m-d H:i:s'),
                $event->reason->description(),
            ));
        });
    }

    private function writeMessageStatus(ConsumerMessage $message, string $status, string $color, bool $finished = false): void
    {
        $name = "{$message->getTopicName()}-{$message->getPartition()}@{$message->getOffset()}";
        $runTime = $this->runTimeForHumans($this->currentMessageStartedAt);

        $dots = max((new Terminal)->getWidth() - mb_strlen($name) - mb_strlen($runTime) - mb_strlen($status) - 27, 0);

        $this->output->writeln(sprintf(
            '  <fg=gray>%s</> %s %s <fg=gray>%s</> <fg=%s;options=bold>%s</>',
            Date::now()->format('Y-m-d H:i:s'),
            $name,
            str_repeat('<fg=gray>.</>', $dots),
            $runTime,
            $color,
            $status,
        ));

        if ($finished) {
            $this->currentMessage = null;
        }
    }

    private function outputIsQuiet(): bool
    {
        return $this->output->getVerbosity() <= OutputInterface::VERBOSITY_QUIET;
    }
}
