<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

class SlotUnavailableException extends Exception
{
    public function __construct(string $message = 'The selected appointment slot is no longer available.')
    {
        parent::__construct($message, 409);
    }
}