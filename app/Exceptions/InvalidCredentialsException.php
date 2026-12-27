<?php

namespace App\Exceptions;

use RuntimeException;

class InvalidCredentialsException extends RuntimeException
{
    public function __construct(public readonly int $retryAfter = 0, string $message = '')
    {
        parent::__construct($message);
    }
}
