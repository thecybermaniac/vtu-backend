<?php

namespace App\Exceptions;

use RuntimeException;

/** The OTP provider could not be used right now. The message is safe to log, never to show a customer. */
class OtpUnavailableException extends RuntimeException {}
