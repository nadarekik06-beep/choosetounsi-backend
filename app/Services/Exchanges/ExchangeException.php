<?php

namespace App\Services\Exchanges;

use App\Services\Returns\ReturnException;

/**
 * An exchange that can't be done as asked. $reason is a stable code the
 * screens react to (price_changed / unavailable: refresh the suggestions).
 */
class ExchangeException extends ReturnException
{
    public function __construct(string $message, public readonly string $reason = 'not_allowed')
    {
        parent::__construct($message);
    }
}
