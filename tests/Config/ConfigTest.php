<?php declare(strict_types=1);

namespace Junges\Kafka\Tests\Config;

use InvalidArgumentException;
use Junges\Kafka\Config\Config;
use Junges\Kafka\Config\Sasl;
use Junges\Kafka\Tests\LaravelKafkaTestCase;
use LogicException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Throwable;

final class ConfigTest extends LaravelKafkaTestCase
{
    #[Test]
    #[TestWith(['maxMessages', 0, 'The consumer can only stop after at least 1 message, [0] given.'])]
    #[TestWith(['maxMessages', -1, 'The consumer can only stop after at least 1 message, [-1] given.'])]
    #[TestWith(['maxTime', 0, 'The consumer can only stop after at least 1 second, [0] given.'])]
    public function it_rejects_limits_below_one(string $argument, int $value, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new Config(...['broker' => 'broker', 'topics' => ['topic'], $argument => $value]);
    }

    #[Test]
    public function it_returns_default_kafka_configuration(): void
    {
        $config = new Config(
            broker: 'broker',
            topics: ['topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            sasl: null,
            dlq: null,
        );

        $expectedOptions = [
            'enable.auto.commit' => 'true',
            'enable.auto.offset.store' => 'false',
            'group.id' => 'group',
            'bootstrap.servers' => 'broker',
            'metadata.broker.list' => 'broker',
            'security.protocol' => 'PLAINTEXT',
        ];

        $this->assertEquals(
            $expectedOptions,
            $config->getConsumerOptions()
        );
    }

    #[Test]
    public function it_disables_automatic_offset_store_with_auto_commit(): void
    {
        $config = new Config(
            broker: 'broker',
            topics: ['topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            sasl: null,
            dlq: null,
            autoCommit: true,
            customOptions: ['enable.auto.offset.store' => 'true'],
        );

        $this->assertTrue($config->shouldStoreOffsetsAfterProcessing());
        $this->assertSame('false', $config->getConsumerOptions()['enable.auto.offset.store']);
    }

    #[Test]
    public function it_skips_failed_messages_matching_the_skip_condition(): void
    {
        $config = new Config(
            broker: 'broker',
            topics: ['topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            sasl: null,
            dlq: null,
            skipFailedMessages: fn (Throwable $throwable) => $throwable instanceof RuntimeException,
        );

        $this->assertTrue($config->shouldSkipFailedMessage(new RuntimeException));
        $this->assertFalse($config->shouldSkipFailedMessage(new LogicException));
    }

    #[Test]
    public function it_retries_failed_messages_matching_the_retry_condition(): void
    {
        $config = new Config(
            broker: 'broker',
            topics: ['topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            sasl: null,
            dlq: null,
            failedMessageRetries: 3,
            failedMessageRetryWhen: fn (Throwable $throwable) => $throwable instanceof RuntimeException,
        );

        $this->assertTrue($config->shouldRetryFailedMessage(new RuntimeException));
        $this->assertFalse($config->shouldRetryFailedMessage(new LogicException));
    }

    #[Test]
    public function it_keeps_automatic_offset_store_with_manual_commit(): void
    {
        $config = new Config(
            broker: 'broker',
            topics: ['topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            sasl: null,
            dlq: null,
            autoCommit: false,
        );

        $this->assertFalse($config->shouldStoreOffsetsAfterProcessing());
        $this->assertArrayNotHasKey('enable.auto.offset.store', $config->getConsumerOptions());
    }

    #[Test]
    public function it_override_default_options_if_using_custom(): void
    {
        $config = new Config(
            broker: 'broker',
            topics: ['topic'],
            securityProtocol: 'PLAINTEXT',
            groupId: 'group',
            sasl: null,
            dlq: null,
            autoCommit: true,
            customOptions: ['auto.offset.reset' => 'smallest', 'compression.codec' => 'gzip']
        );

        $expectedOptions = [
            'auto.offset.reset' => 'smallest',
            'enable.auto.commit' => 'true',
            'enable.auto.offset.store' => 'false',
            'group.id' => 'group',
            'bootstrap.servers' => 'broker',
            'metadata.broker.list' => 'broker',
            'security.protocol' => 'PLAINTEXT',
        ];

        $this->assertEquals(
            $expectedOptions,
            $config->getConsumerOptions()
        );
    }

    #[Test]
    public function it_uses_sasl_config_when_set(): void
    {
        $config = new Config(
            broker: 'broker',
            topics: ['topic'],
            securityProtocol: 'SASL_SSL',
            groupId: 'group',
            sasl: new Sasl('foo', 'bar', 'SCRAM-SHA-512'),
            dlq: null,
            autoCommit: true,
            customOptions: ['auto.offset.reset' => 'smallest', 'compression.codec' => 'gzip']
        );

        $expectedOptions = [
            'auto.offset.reset' => 'smallest',
            'enable.auto.commit' => 'true',
            'enable.auto.offset.store' => 'false',
            'group.id' => 'group',
            'bootstrap.servers' => 'broker',
            'metadata.broker.list' => 'broker',
            'security.protocol' => 'SASL_SSL',
            'sasl.username' => 'foo',
            'sasl.password' => 'bar',
            'sasl.mechanisms' => 'SCRAM-SHA-512',
        ];

        $this->assertEquals(
            $expectedOptions,
            $config->getConsumerOptions()
        );
    }

    #[Test]
    public function it_returns_producer_options(): void
    {
        $sasl = new Sasl(
            username: 'user',
            password: 'pass',
            mechanism: 'mec'
        );

        $config = new Config(
            broker: 'broker',
            topics: ['topic'],
            securityProtocol: 'SASL_PLAINTEXT',
            groupId: 'group',
            sasl: $sasl,
            dlq: null,
        );

        $expectedOptions = [
            'bootstrap.servers' => 'broker',
            'sasl.username' => 'user',
            'sasl.password' => 'pass',
            'sasl.mechanisms' => 'mec',
            'metadata.broker.list' => 'broker',
            'security.protocol' => 'SASL_PLAINTEXT',
        ];

        $this->assertEquals(
            $expectedOptions,
            $config->getProducerOptions()
        );
    }

    #[Test]
    public function it_accepts_custom_options_for_producers_config(): void
    {
        $customOptions = [
            'bootstrap.servers' => '[REMOTE_ADDRESS]',
            'metadata.broker.list' => '[REMOTE_ADDRESS]',
            'security.protocol' => 'SASL_SSL',
            'sasl.mechanisms' => 'PLAIN',
            'sasl.username' => '[API_KEY]',
            'sasl.password' => '[API_KEY]',
        ];

        $config = new Config(
            broker: 'broker',
            topics: ['topic'],
            securityProtocol: 'SASL_PLAINTEXT',
            groupId: 'group',
            dlq: null,
            customOptions: $customOptions
        );

        $expectedOptions = [
            'bootstrap.servers' => '[REMOTE_ADDRESS]',
            'metadata.broker.list' => '[REMOTE_ADDRESS]',
            'security.protocol' => 'SASL_SSL',
            'sasl.mechanisms' => 'PLAIN',
            'sasl.username' => '[API_KEY]',
            'sasl.password' => '[API_KEY]',
        ];

        $this->assertEquals(
            $expectedOptions,
            $config->getProducerOptions()
        );
    }

    #[Test]
    public function it_adds_the_sasl_credentials_to_the_options(): void
    {
        $config = new Config(
            broker: 'broker',
            topics: ['topic'],
            securityProtocol: 'SASL_SSL',
            groupId: 'group',
            sasl: new Sasl(
                username: 'username',
                password: 'password',
                mechanism: 'mechanisms',
            ),
            dlq: null
        );

        $expectedOptions = [
            'bootstrap.servers' => 'broker',
            'metadata.broker.list' => 'broker',
            'security.protocol' => 'SASL_SSL',
            'sasl.mechanisms' => 'mechanisms',
            'sasl.username' => 'username',
            'sasl.password' => 'password',
        ];

        $this->assertEquals(
            $expectedOptions,
            $config->getProducerOptions()
        );
    }

    #[Test]
    public function it_sets_the_security_protocol_when_not_using_sasl(): void
    {
        $config = new Config(
            broker: 'broker',
            topics: ['topic'],
            securityProtocol: 'SSL',
            groupId: 'group',
        );

        $this->assertSame('SSL', $config->getProducerOptions()['security.protocol']);
        $this->assertSame('SSL', $config->getConsumerOptions()['security.protocol']);
    }

    #[Test]
    public function it_converts_boolean_options_to_strings(): void
    {
        $config = new Config(
            broker: 'broker',
            topics: ['topic'],
            customOptions: ['enable.idempotence' => true, 'enable.partition.eof' => false],
        );

        $this->assertSame('true', $config->getProducerOptions()['enable.idempotence']);
        $this->assertSame('false', $config->getConsumerOptions()['enable.partition.eof']);
    }

    #[Test]
    public function it_converts_every_option_to_a_string(): void
    {
        $config = new Config(
            broker: 'broker',
            topics: ['topic'],
            groupId: 'group',
            customOptions: ['session.timeout.ms' => 10000, 'queue.buffering.max.ms' => 5],
        );

        $this->assertSame('10000', $config->getConsumerOptions()['session.timeout.ms']);
        $this->assertSame('5', $config->getProducerOptions()['queue.buffering.max.ms']);
        $this->assertInstanceOf(\RdKafka\Conf::class, $config->makeConf($config->getConsumerOptions()));
    }
}
