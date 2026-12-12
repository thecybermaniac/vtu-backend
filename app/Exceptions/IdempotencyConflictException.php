<?php

namespace App\Exceptions;

use RuntimeException;

class IdempotencyConflictException extends RuntimeException
{
    public function __construct(string $message = "This Idempotency-Key was already used for a different request.")
    {
        parent::__construct($message);
    }
}
