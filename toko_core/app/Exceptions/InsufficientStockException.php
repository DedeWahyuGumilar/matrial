<?php

namespace App\Exceptions;

use DomainException;

class InsufficientStockException extends DomainException
{
    public function __construct(
        string $message,
        public readonly int $productId,
        public readonly string $productName,
        public readonly float $requestedBaseQty,
        public readonly float $availableBaseQty,
    ) {
        parent::__construct($message);
    }
}
