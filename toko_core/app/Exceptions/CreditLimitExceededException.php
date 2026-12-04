<?php

namespace App\Exceptions;

use DomainException;

class CreditLimitExceededException extends DomainException
{
    public function __construct(
        string $message,
        public readonly int $customerId,
        public readonly string $customerName,
        public readonly float $creditLimit,
        public readonly float $currentArBalance,
        public readonly float $attemptedNewArAmount,
    ) {
        parent::__construct($message);
    }
}
