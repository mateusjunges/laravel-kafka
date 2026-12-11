<?php declare(strict_types=1);

namespace Junges\Kafka\Exceptions\Transactions;

use LogicException;

final class TransactionRequired extends LogicException
{
    public static function forConnection(string $connection): self
    {
        return new self(
            "The [{$connection}] Kafka connection has a [transactional.id], so its messages can only be published inside a transaction. "
            ."Publish them in the callback of Kafka::connection('{$connection}')->transaction()."
        );
    }
}
