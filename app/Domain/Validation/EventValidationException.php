<?php

namespace App\Domain\Validation;

use RuntimeException;

class EventValidationException extends RuntimeException
{
    public function __construct(public readonly string $errorCode)
    {
        parent::__construct($errorCode);
    }
}