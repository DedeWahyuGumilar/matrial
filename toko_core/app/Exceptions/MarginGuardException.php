<?php

namespace App\Exceptions;

use DomainException;

class MarginGuardException extends DomainException
{
    public function __construct(
        string $message,
        public readonly int $productId,
        public readonly string $productName,
        public readonly float $attemptedNetUnitPrice,
        public readonly float $minimumAllowedUnitPrice,
    ) {
        parent::__construct($message);
    }
}
