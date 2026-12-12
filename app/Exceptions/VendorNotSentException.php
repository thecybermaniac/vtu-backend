<?php

namespace App\Exceptions;

use RuntimeException;

/** Thrown when we failed before anything reached the vendor, so a refund is safe. */
class VendorNotSentException extends RuntimeException {}
