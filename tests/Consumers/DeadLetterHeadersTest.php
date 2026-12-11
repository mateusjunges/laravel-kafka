<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Consumers;

use Exception;
use Illuminate\Support\Facades\Date;
use Junges\Kafka\Consumers\DeadLetterHeaders;
use Junges\Kafka\Message\ConsumedMessage;
use Junges\Kafka\Tests\LaravelKafkaTestCase;
use PDOException;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class DeadLetterHeadersTest extends LaravelKafkaTestCase
{
    #[Test]
    public function it_describes_the_original_message_and_the_last_failed_attempt(): void
    {
        Date::setTestNow(Date::createFromTimestampMs(1_800_000_000_123));

        $message = new ConsumedMessage('orders', 3, ['x-trace' => 'trace'], 'body', 'key', 42, 1_700_000_000_000);

        $headers = DeadLetterHeaders::for($message->withAttempts(3), new RuntimeException('fail', 7), $message->getHeaders(), 'billing');

        $this->assertSame([
            'x-trace' => 'trace',
            DeadLetterHeaders::ORIGINAL_TOPIC => 'orders',
            DeadLetterHeaders::ORIGINAL_PARTITION => '3',
            DeadLetterHeaders::ORIGINAL_OFFSET => '42',
            DeadLetterHeaders::ORIGINAL_TIMESTAMP => '1700000000000',
            DeadLetterHeaders::CONSUMER_GROUP => 'billing',
            DeadLetterHeaders::ATTEMPTS => '3',
            DeadLetterHeaders::FAILED_AT => '1800000000123',
            DeadLetterHeaders::EXCEPTION_CLASS => RuntimeException::class,
            DeadLetterHeaders::EXCEPTION_MESSAGE => 'fail',
            DeadLetterHeaders::EXCEPTION_CODE => '7',
        ], $headers);
    }

    #[Test]
    public function it_omits_what_is_unknown(): void
    {
        $withoutTimestamp = DeadLetterHeaders::for(new ConsumedMessage('orders', 0, [], null, null, 0, -1), new RuntimeException('fail'), [], null);
        $withNullTimestamp = DeadLetterHeaders::for(new ConsumedMessage('orders', 0, [], null, null, 0, null), new RuntimeException('fail'), [], null);

        foreach ([$withoutTimestamp, $withNullTimestamp] as $headers) {
            $this->assertArrayNotHasKey(DeadLetterHeaders::ORIGINAL_TIMESTAMP, $headers);
            $this->assertArrayNotHasKey(DeadLetterHeaders::CONSUMER_GROUP, $headers);
            $this->assertSame('0', $headers[DeadLetterHeaders::ORIGINAL_OFFSET]);
        }
    }

    #[Test]
    public function it_keeps_string_exception_codes(): void
    {
        $exception = new class('Duplicate entry') extends PDOException
        {
            protected $code = '23000';
        };

        $headers = DeadLetterHeaders::for(new ConsumedMessage('orders'), $exception, [], null);

        $this->assertSame('23000', $headers[DeadLetterHeaders::EXCEPTION_CODE]);
    }

    #[Test]
    public function it_cuts_long_exception_messages_without_splitting_characters(): void
    {
        $headers = DeadLetterHeaders::for(new ConsumedMessage('orders'), new Exception('a'.str_repeat('é', 5000)), [], null);

        $message = $headers[DeadLetterHeaders::EXCEPTION_MESSAGE];

        $this->assertSame(4095, mb_strlen($message, '8bit'));
        $this->assertTrue(mb_check_encoding($message, 'UTF-8'));
    }

    #[Test]
    public function it_keeps_numeric_header_names_of_the_original_message(): void
    {
        $headers = DeadLetterHeaders::for(new ConsumedMessage('orders'), new RuntimeException('fail'), ['123' => 'value'], null);

        $this->assertSame('value', $headers[123]);
        $this->assertArrayNotHasKey(0, $headers);
    }
}
