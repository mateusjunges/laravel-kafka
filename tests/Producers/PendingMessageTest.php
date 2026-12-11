<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Producers;

use Junges\Kafka\Contracts\ProducerMessage;
use Junges\Kafka\Facades\Kafka;
use Junges\Kafka\Message\Message;
use Junges\Kafka\Tests\LaravelKafkaTestCase;
use PHPUnit\Framework\Attributes\Test;

final class PendingMessageTest extends LaravelKafkaTestCase
{
    #[Test]
    public function it_keeps_changes_made_before_replacing_the_message(): void
    {
        $message = Kafka::publish('orders')
            ->withKey('order-1')
            ->withHeader('source', 'api')
            ->withMessage(Message::create()->withBody(['id' => 1]))
            ->getMessage();

        $this->assertSame('order-1', $message->getKey());
        $this->assertSame('api', $message->getHeaders()['source']);
        $this->assertSame(['id' => 1], $message->getBody());
    }

    #[Test]
    public function it_applies_the_changes_in_the_order_they_were_made(): void
    {
        $message = Kafka::publish('orders')
            ->withHeader('source', 'api')
            ->withHeaders(['tenant' => 'acme'])
            ->withHeader('status', 'paid')
            ->getMessage();

        $this->assertArrayNotHasKey('source', $message->getHeaders());
        $this->assertSame('acme', $message->getHeaders()['tenant']);
        $this->assertSame('paid', $message->getHeaders()['status']);
    }

    #[Test]
    public function it_does_not_modify_the_given_message(): void
    {
        $original = Message::create()->withBody(['id' => 1]);

        Kafka::fake();

        Kafka::publish('orders')->withMessage($original)->withKey('order-1')->send();

        $this->assertNull($original->getTopicName());
        $this->assertNull($original->getKey());
        Kafka::assertPublishedOn('orders', callback: fn (Message $message) => $message->getKey() === 'order-1');
    }

    #[Test]
    public function the_topic_given_to_publish_is_only_used_when_the_message_has_no_topic(): void
    {
        $this->assertSame('payments', Kafka::publish('orders')->withMessage(Message::create('payments'))->getMessage()->getTopicName());
        $this->assertSame('orders', Kafka::publish('orders')->withMessage(Message::create())->getMessage()->getTopicName());
    }

    #[Test]
    public function on_topic_overrides_the_topic_of_the_message_in_any_order(): void
    {
        $this->assertSame('refunds', Kafka::publish()->onTopic('refunds')->withMessage(Message::create('payments'))->getMessage()->getTopicName());
        $this->assertSame('refunds', Kafka::publish()->withMessage(Message::create('payments'))->onTopic('refunds')->getMessage()->getTopicName());
    }

    #[Test]
    public function it_creates_the_message_bound_to_the_producer_message_contract(): void
    {
        $this->app->bind(ProducerMessage::class, fn () => new TenantProducerMessage);

        $this->assertInstanceOf(TenantProducerMessage::class, Kafka::publish('orders')->getMessage());
    }

    #[Test]
    public function it_copies_the_message_given_as_the_producer_message_instance(): void
    {
        $this->app->instance(ProducerMessage::class, $template = new TenantProducerMessage);

        $first = Kafka::publish('orders')->withKey('order-1')->withBody(['id' => 1])->getMessage();
        $second = Kafka::publish('orders')->getMessage();

        $this->assertInstanceOf(TenantProducerMessage::class, $first);
        $this->assertSame('order-1', $first->getKey());
        $this->assertNull($second->getKey(), 'Changes to a pending message are not applied to the shared message.');
        $this->assertSame([], $second->getBody());
        $this->assertNull($template->getKey());
    }

    #[Test]
    public function it_copies_the_message_of_a_singleton_binding(): void
    {
        $this->app->singleton(ProducerMessage::class, fn () => new TenantProducerMessage);

        Kafka::publish('orders')->withKey('order-1')->getMessage();

        $this->assertNull(Kafka::publish('orders')->getMessage()->getKey());
    }

    #[Test]
    public function it_applies_the_extenders_of_the_producer_message_contract(): void
    {
        $this->app->extend(ProducerMessage::class, fn (ProducerMessage $message) => $message->withHeader('tenant', 'acme'));

        $this->assertSame('acme', Kafka::publish('orders')->getMessage()->getHeaders()['tenant']);
    }

    #[Test]
    public function it_runs_the_resolving_callbacks_of_the_types_a_message_is(): void
    {
        $this->app->afterResolving(Message::class, fn (Message $message) => $message->withHeader('tenant', 'acme'));

        $this->assertSame('acme', Kafka::publish('orders')->getMessage()->getHeaders()['tenant']);
    }

    #[Test]
    public function it_runs_the_global_resolving_callbacks(): void
    {
        $this->app->resolving(function (mixed $object) {
            if ($object instanceof Message) {
                $object->withHeader('tenant', 'acme');
            }
        });

        $this->assertSame('acme', Kafka::publish('orders')->getMessage()->getHeaders()['tenant']);
    }

    #[Test]
    public function it_resolves_the_class_the_producer_message_contract_is_an_alias_of(): void
    {
        $this->app->alias(TenantProducerMessage::class, ProducerMessage::class);

        $this->assertInstanceOf(TenantProducerMessage::class, Kafka::publish('orders')->getMessage());
    }

    #[Test]
    public function changes_made_after_getting_the_message_do_not_change_it(): void
    {
        $pending = Kafka::publish('orders')->withBody(['id' => 1]);

        $message = $pending->getMessage();
        $pending->withBody(['id' => 2]);

        $this->assertSame(['id' => 1], $message->getBody());
        $this->assertSame(['id' => 2], $pending->getMessage()->getBody());
    }

    #[Test]
    public function changes_made_after_sending_do_not_change_the_message_sent(): void
    {
        Kafka::fake();

        $pending = Kafka::publish('orders')->withBody(['id' => 1]);
        $pending->send();
        $pending->withBody(['id' => 2])->send();

        Kafka::assertPublished(fn ($message) => $message->getBody() === ['id' => 1]);
        Kafka::assertPublished(fn ($message) => $message->getBody() === ['id' => 2]);
    }
}

final class TenantProducerMessage extends Message {}
