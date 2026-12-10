<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Concerns;

use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Producers\Producer;
use Mockery as m;
use RdKafka\Message;
use RdKafka\Producer as KafkaProducer;
use RdKafka\ProducerTopic;
use ReflectionMethod;

trait RejectsDeliveries
{
    /** @var array<string, int> How many of the next messages published to each topic Kafka rejects. */
    private array $rejections = [];

    /**
     * Mock the Kafka producers, which reject the given number of messages published to the topic when they are
     * flushed, reporting their delivery to the producer of their connection, as librdkafka does while flushing.
     * A flush that does not succeed returns the given error without reporting anything, like a timeout. A list of
     * results sets the result of each producer, in the order they are created, and the following ones succeed.
     *
     * @param  int|list<int>  $flushResult
     */
    protected function rejectNextDeliveriesTo(string $topic, int $times = 1, int|array $flushResult = RD_KAFKA_RESP_ERR_NO_ERROR): void
    {
        $this->rejections[$topic] = $times;
        $flushResults = is_array($flushResult) ? $flushResult : null;

        $this->app->bind(KafkaProducer::class, function () use ($flushResult, &$flushResults) {
            $queued = [];

            if ($flushResults !== null) {
                $flushResult = array_shift($flushResults) ?? RD_KAFKA_RESP_ERR_NO_ERROR;
            }

            $producer = m::mock(KafkaProducer::class);
            $producer->shouldReceive('poll');
            $producer->shouldReceive('newTopic')->andReturnUsing(function (string $name) use (&$queued) {
                $topic = m::mock(ProducerTopic::class);
                $topic->shouldReceive('producev')->andReturnUsing(function (...$arguments) use ($name, &$queued) {
                    $queued[] = [$name, $arguments[6] ?? null];
                });

                return $topic;
            });
            $producer->shouldReceive('flush')->andReturnUsing(function () use ($producer, $flushResult, &$queued) {
                if ($flushResult !== RD_KAFKA_RESP_ERR_NO_ERROR) {
                    return $flushResult;
                }

                foreach (array_splice($queued, 0) as [$name, $opaque]) {
                    $report = new Message;
                    $report->err = ($this->rejections[$name] ?? 0) > 0 ? RD_KAFKA_RESP_ERR_TOPIC_AUTHORIZATION_FAILED : RD_KAFKA_RESP_ERR_NO_ERROR;
                    $report->topic_name = $name;
                    $report->partition = 0;
                    $report->offset = 0;
                    $report->headers = [];
                    $report->opaque = $opaque;

                    if ($report->err !== RD_KAFKA_RESP_ERR_NO_ERROR) {
                        $this->rejections[$name]--;
                    }

                    $owner = $this->producerUsing($producer);
                    (new ReflectionMethod($owner, 'handleDeliveryReport'))->invoke($owner, $report);
                }

                return RD_KAFKA_RESP_ERR_NO_ERROR;
            });

            return $producer;
        });
    }

    /** Get the producer of the connection using the given Kafka producer. */
    private function producerUsing(KafkaProducer $kafkaProducer): Producer
    {
        foreach (array_keys(config('kafka.connections')) as $connection) {
            $producer = Kafka::connection($connection)->producer();

            if ((fn () => $this->producer)->call($producer) === $kafkaProducer) {
                return $producer;
            }
        }

        $this->fail('No connection uses the Kafka producer.');
    }
}
