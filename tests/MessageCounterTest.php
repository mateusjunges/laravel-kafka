<?php declare(strict_types=1);

namespace Junges\Kafka\Tests;

use Junges\Kafka\MessageCounter;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MessageCounterTest extends TestCase
{
    #[Test]
    public function the_limit_stays_reached_once_more_messages_are_counted(): void
    {
        $counter = new MessageCounter(2);

        $this->assertFalse($counter->add()->maxMessagesLimitReached());
        $this->assertTrue($counter->add()->maxMessagesLimitReached());
        $this->assertTrue($counter->add()->maxMessagesLimitReached());
    }

    #[Test]
    public function there_is_no_limit_without_a_maximum(): void
    {
        $counter = new MessageCounter(null);

        $this->assertFalse($counter->maxMessagesLimitReached());
        $this->assertFalse($counter->add()->maxMessagesLimitReached());
    }

    #[Test]
    public function it_can_be_reset(): void
    {
        $counter = (new MessageCounter(1))->add();

        $this->assertSame(0, $counter->reset()->messagesCounted());
        $this->assertFalse($counter->maxMessagesLimitReached());
    }
}
