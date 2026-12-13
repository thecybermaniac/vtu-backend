<?php

namespace App\Exceptions;

use RuntimeException;

class ServiceUnavailableException extends RuntimeException
{
    public function __construct(string $message = "This service is temporarily unavailable. Please try again later.")
    {
        parent::__construct($message);
    }
}
