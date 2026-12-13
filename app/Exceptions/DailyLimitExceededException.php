<?php

namespace App\Exceptions;

use RuntimeException;

class DailyLimitExceededException extends RuntimeException
{
    public function __construct(string $message = "This purchase would exceed your daily limit.")
    {
        parent::__construct($message);
    }
}
