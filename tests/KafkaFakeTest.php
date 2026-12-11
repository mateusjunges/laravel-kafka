<?php declare(strict_types=1);

namespace Junges\Kafka\Tests;

use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Junges\Kafka\Connection;
use Junges\Kafka\Contracts\Consumer as ConsumerContract;
use Junges\Kafka\Contracts\ConsumerMessage;
use Junges\Kafka\Events\MessageSentToDLQ;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Message\ConsumedMessage;
use Junges\Kafka\Message\Message;
use Junges\Kafka\Support\Testing\Fakes\KafkaFake;
use Override;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Constraint\ExceptionMessageIsOrContains;
use PHPUnit\Framework\ExpectationFailedException;
use RuntimeException;

final class KafkaFakeTest extends LaravelKafkaTestCase
{
    private KafkaFake $fake;

    private ConsumerContract $consumer;

    #[Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->fake = new KafkaFake;
    }

    #[Test]
    public function it_stores_published_messages_on_array(): void
    {
        $producer = $this->fake->publish()
            ->onTopic('topic')
            ->withBody(['test' => ['test']])
            ->withHeaders(['custom' => 'header'])
            ->withKey(Str::uuid()->toString());

        $producer->send();

        $this->fake->assertPublished($producer->getMessage());
    }

    #[Test]
    public function it_stores_multiple_messages(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->fake->publish()
                ->onTopic('topic')
                ->withBody('test')
                ->send();
        }

        $this->fake->assertPublishedTimes(3);
    }

    #[Test]
    public function it_stores_multiple_messages_when_publishing_async(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->fake->publish()
                ->onTopic('topic')
                ->withBody('test')
                ->send();
        }

        $this->fake->assertPublishedTimes(3);
    }

    #[Test]
    public function assert_published(): void
    {
        try {
            $this->fake->assertPublished(new Message('foo'));
        } catch (ExpectationFailedException $exception) {
            $this->assertThat($exception, new ExceptionMessageIsOrContains('The expected message was not published.'));
        }

        $producer = $this->fake->publish()
            ->onTopic('topic')
            ->withBody(['test' => ['test']])
            ->withHeaders(['custom' => 'header'])
            ->withKey(Str::uuid()->toString());
        $producer->send();

        $this->fake->assertPublished($producer->getMessage());
    }

    #[Test]
    public function assert_published_times(): void
    {
        try {
            $this->fake->assertPublished(new Message('foo'));
        } catch (ExpectationFailedException $exception) {
            $this->assertThat($exception, new ExceptionMessageIsOrContains('The expected message was not published.'));
        }

        $producer = $this->fake->publish()
            ->onTopic('topic')
            ->withBody(['test' => ['test']])
            ->withHeaders(['custom' => 'header'])
            ->withKey(Str::uuid()->toString());

        $producer->send();

        $this->fake->assertPublishedTimes(1, $producer->getMessage());

        $producer->send();

        $this->fake->assertPublishedTimes(2, $producer->getMessage());

        try {
            $this->fake->assertPublishedTimes(2);
        } catch (ExpectationFailedException $exception) {
            $this->assertThat($exception, new ExceptionMessageIsOrContains('Kafka published 1 messages instead of 2.'));
        }
    }

    #[Test]
    public function it_can_perform_assertions_on_published_messages(): void
    {
        $producer = $this->fake->publish()
            ->onTopic('topic')
            ->withBody(['test' => ['test']])
            ->withHeaders(['custom' => 'header'])
            ->withKey($uuid = Str::uuid()->toString());

        $producer->send();

        $this->fake->assertPublished($producer->getMessage());

        $this->fake->assertPublished($producer->getMessage(), fn ($message) => $message->getKey() === $uuid);

        $this->fake->assertPublished($message = $producer->getMessage(), fn () => $message->getKey() === $uuid);

        try {
            $this->fake->assertPublished($message = $producer->getMessage(), fn () => $message->getKey() === 'not-published-uuid');
        } catch (ExpectationFailedException $exception) {
            $this->assertThat($exception, new ExceptionMessageIsOrContains('The expected message was not published.'));
        }
    }

    #[Test]
    public function assert_published_on(): void
    {
        $producer = $this->fake->publish()
            ->onTopic('topic')
            ->withBody(['test' => ['test']])
            ->withHeaders(['custom' => 'header'])
            ->withKey(Str::uuid()->toString());

        $producer->send();

        $this->fake->assertPublished($producer->getMessage());

        $this->fake->assertPublishedOn('topic', $producer->getMessage());

        try {
            $this->fake->assertPublishedOn('not-published-on-this-topic', $producer->getMessage());

            $this->fail('The assertion should fail.');
        } catch (ExpectationFailedException $exception) {
            $this->assertThat($exception, new ExceptionMessageIsOrContains('The expected message was not published on the [not-published-on-this-topic] topic.'));
        }
    }

    #[Test]
    public function assert_published_on_by_specifying_message_object(): void
    {
        $message = Message::create()->withBody(['test' => ['test']])->withHeaders(['custom' => 'header'])->withKey(Str::uuid()->toString());

        $producer = $this->fake->publish()->onTopic('topic')->withMessage($message);

        $producer->send();

        $this->fake->assertPublished($producer->getMessage());

        $this->fake->assertPublishedOn('topic', $producer->getMessage());

        try {
            $this->fake->assertPublishedOn('not-published-on-this-topic', $producer->getMessage());

            $this->fail('The assertion should fail.');
        } catch (ExpectationFailedException $exception) {
            $this->assertThat($exception, new ExceptionMessageIsOrContains('The expected message was not published on the [not-published-on-this-topic] topic.'));
        }
    }

    #[Test]
    public function assert_published_on_times(): void
    {
        $producer = $this->fake->publish()
            ->onTopic('topic')
            ->withBody(['test' => ['test']])
            ->withHeaders(['custom' => 'header'])
            ->withKey(Str::uuid()->toString());

        $producer->send();

        $this->fake->assertPublished($producer->getMessage());

        $this->fake->assertPublishedOnTimes('topic', 1, $producer->getMessage());

        try {
            $this->fake->assertPublishedOnTimes('topic', 4, $producer->getMessage());

            $this->fail('The assertion should fail.');
        } catch (ExpectationFailedException $exception) {
            $this->assertThat($exception, new ExceptionMessageIsOrContains('Kafka published 1 messages on the [topic] topic instead of 4.'));
        }
    }

    #[Test]
    public function i_can_perform_assertions_using_assert_published_on(): void
    {
        $producer = $this->fake->publish()
            ->onTopic('topic')
            ->withBody(['test' => ['test']])
            ->withHeaders(['custom' => 'header'])
            ->withKey($uuid = Str::uuid()->toString());

        $producer->send();

        $this->fake->assertPublished($producer->getMessage());

        $this->fake->assertPublishedOn('topic', $producer->getMessage());

        try {
            $this->fake->assertPublishedOn('topic', $producer->getMessage(), fn ($message) => $message->getKey() === 'different-key');

            $this->fail('The assertion should fail.');
        } catch (ExpectationFailedException $exception) {
            $this->assertThat($exception, new ExceptionMessageIsOrContains('The expected message was not published on the [topic] topic.'));
        }

        $this->fake->assertPublishedOn('topic', $producer->getMessage(), fn ($message) => $message->getKey() === $uuid);
    }

    #[Test]
    public function nothing_published(): void
    {
        $this->fake->assertNothingPublished();

        $this->fake->publish()->withMessage(new Message('foo'))->send();

        try {
            $this->fake->assertNothingPublished();
        } catch (ExpectationFailedException $exception) {
            $this->assertThat($exception, new ExceptionMessageIsOrContains('Messages were published unexpectedly.'));
        }
    }

    #[Test]
    public function fake_consumer(): void
    {
        Kafka::fake();

        $message = new ConsumedMessage(
            topicName: 'test-topic',
            partition: 0,
            headers: [],
            body: ['test'],
            key: null,
            offset: 0,
            timestamp: 0
        );

        Kafka::shouldReceiveMessages($message);

        $consumer = Kafka::consumer()
            ->subscribe(['test-topic'])
            ->withBrokers('localhost:9092')
            ->withGroupId('group')
            ->withHandler(fn (ConsumerMessage $message) => $this->assertEquals($message, $message))
            ->build();

        $consumer->consume();
    }

    #[Test]
    public function fake_consumer_with_single_multiple_messages(): void
    {
        Kafka::fake();

        $messages = [
            new ConsumedMessage(
                topicName: 'test-topic',
                partition: 0,
                headers: [],
                body: ['test'],
                key: null,
                offset: 0,
                timestamp: 0
            ),
            new ConsumedMessage(
                topicName: 'test-topic-2',
                partition: 0,
                headers: [],
                body: ['test2'],
                key: null,
                offset: 0,
                timestamp: 0
            ),
        ];

        Kafka::shouldReceiveMessages($messages);

        $consumedMessages = [];

        $consumer = Kafka::consumer(['test-topic'])
            ->withHandler(function (ConsumerMessage $message) use (&$consumedMessages) {
                $consumedMessages[] = $message;
            })
            ->build();

        $consumer->consume();

        $this->assertEquals(
            array_map(fn (ConsumerMessage $message, ConsumerMessage $consumed) => $message->withHeaders($consumed->getHeaders()), $messages, $consumedMessages),
            $consumedMessages,
            'Only the headers differ, as the messages were given an id.',
        );
        $this->assertEquals(count($messages), $consumer->consumedMessagesCount());
    }

    #[Test]
    public function fake_consumers_count_the_message_limit_again_on_each_call_to_consume(): void
    {
        Kafka::fake();
        Kafka::shouldReceiveMessages([
            new ConsumedMessage('orders', body: ['first']),
            new ConsumedMessage('orders', body: ['second'], offset: 1),
        ]);

        $handled = [];

        $consumer = Kafka::consumer(['orders'])
            ->withHandler(function (ConsumerMessage $message) use (&$handled) {
                $handled[] = $message->getBody();
            })
            ->stopAfterMessages(1)
            ->build();

        $consumer->consume();
        $consumer->consume();

        $this->assertSame([['first'], ['first']], $handled, 'Faked consumers replay their messages from the first one on each run.');
        $this->assertSame(1, $consumer->consumedMessagesCount());
    }

    #[Test]
    public function fake_consumers_give_messages_without_an_id_one_like_real_consumers(): void
    {
        config(['kafka.message_id_key' => 'x-message-id']);

        Kafka::fake();
        Kafka::shouldReceiveMessages([
            new TenantMessage('orders', body: ['first'], headers: ['tenant' => 'acme']),
            new ConsumedMessage('orders', body: ['second'], headers: ['x-message-id' => 'given-id'], offset: 1),
        ]);

        $handled = [];

        $consumer = Kafka::consumer(['orders'])
            ->withHandler(function (ConsumerMessage $message) use (&$handled) {
                $handled[] = $message;
            })
            ->build();

        $consumer->consume();

        $this->assertInstanceOf(TenantMessage::class, $handled[0]);
        $this->assertSame('acme', $handled[0]->getHeaders()['tenant']);
        $this->assertTrue(Str::isUuid($handled[0]->getMessageIdentifier()));
        $this->assertSame('given-id', $handled[1]->getMessageIdentifier());

        $consumer->consume();

        $this->assertSame($handled[0]->getMessageIdentifier(), $handled[2]->getMessageIdentifier(), 'A message keeps its id when consumed again.');
    }

    #[Test]
    public function a_message_keeps_its_id_through_retries_and_the_dead_letter_queue(): void
    {
        Event::fake([MessageSentToDLQ::class]);
        Kafka::fake();
        Kafka::shouldReceiveMessages(new ConsumedMessage('orders', body: ['fails']));

        $identifiers = [];

        Kafka::consumer(['orders'])
            ->withHandler(function (ConsumerMessage $message) use (&$identifiers) {
                $identifiers[] = $message->getMessageIdentifier();

                throw new RuntimeException('failed');
            })
            ->retryFailedMessages(1)
            ->withDlq()
            ->build()
            ->consume();

        $this->assertCount(2, $identifiers);
        $this->assertSame($identifiers[0], $identifiers[1]);
        Event::assertDispatched(MessageSentToDLQ::class, fn (MessageSentToDLQ $event) => $event->getMessageIdentifier() === $identifiers[0]);
    }

    #[Test]
    public function a_received_message_does_its_job(): void
    {
        Kafka::fake();

        $now = Carbon::create(1998, 8, 11, 4, 30);

        $posts = [
            1 => [
                'id' => 1,
                'published_at' => null,
                'title' => 'Hey Jude',
                'content' => "Don't make it bad, take a sad song and make it better",
            ],
        ];

        Carbon::setTestNow($now);

        $messages = [
            new ConsumedMessage(
                topicName: 'mark-post-as-published-topic',
                partition: 0,
                headers: [],
                body: ['post_id' => 1],
                key: null,
                offset: 0,
                timestamp: 0
            ),
        ];

        Kafka::shouldReceiveMessages($messages);

        $consumer = Kafka::consumer(['mark-post-as-published-topic'])
            ->withHandler(function (ConsumerMessage $message) use (&$posts) {
                $post = $posts[$message->getBody()['post_id']];

                $post['published_at'] = now()->format('Y-m-d H:i:s');

                $posts[1] = $post;

                return 0;
            })->build();

        $consumer->consume();

        $this->assertEquals('1998-08-11 04:30:00', $posts[1]['published_at']);
    }

    #[Test]
    public function stop_fake_consumer(): void
    {
        Kafka::fake();

        $messages = [
            new ConsumedMessage(
                topicName: 'test-topic',
                partition: 0,
                headers: [],
                body: ['test'],
                key: null,
                offset: 0,
                timestamp: 0
            ),
            new ConsumedMessage(
                topicName: 'test-topic-2',
                partition: 0,
                headers: [],
                body: ['test2'],
                key: null,
                offset: 0,
                timestamp: 0
            ),
        ];

        Kafka::shouldReceiveMessages($messages);

        $stopped = false;
        $this->consumer = Kafka::consumer(['test-topic'])
            ->withHandler(function (ConsumerMessage $message) use (&$stopped) {
                // stop consumer after first message
                $this->consumer->stopConsuming();
            })
            ->onStopConsuming(function () use (&$stopped) {
                $stopped = true;
            })
            ->build();

        $this->consumer->consume();

        // testing stop callback
        $this->assertTrue($stopped);
        // should have consumed only one message
        $this->assertEquals(1, $this->consumer->consumedMessagesCount());
    }

    #[Test]
    public function it_can_handle_macros(): void
    {
        Kafka::macro('onTopicExample', fn () => 'this is a test');

        $this->assertSame('this is a test', $this->fake->onTopicExample());
    }

    #[Test]
    public function transactions_record_their_messages(): void
    {
        config(['kafka.connections.default.producer.options' => ['transactional.id' => 'app']]);

        Kafka::fake();

        $result = Kafka::transaction(function (Connection $connection) {
            $connection->publish('ledger')->withBody(['amount' => 10])->send();

            return 'done';
        });

        $this->assertSame('done', $result);
        Kafka::assertPublishedOn('ledger');
    }

    #[Test]
    public function faked_connections_have_no_lag(): void
    {
        Kafka::fake();

        $this->assertSame([], Kafka::lag('orders-group', ['orders']));
    }
}

class TenantMessage extends ConsumedMessage {}
