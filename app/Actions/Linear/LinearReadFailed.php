<?php

namespace App\Actions\Linear;

use RuntimeException;

/**
 * Why Hub couldn't read something from Linear. The message is one of Hub's own sentences and is printed, so never put
 * Linear's message, the key, or anything a person wrote in it, and never give it a previous exception: Laravel's and
 * Guzzle's quote what was sent and answered.
 */
class LinearReadFailed extends RuntimeException
{
    public function __construct(string $reason)
    {
        parent::__construct($reason);
    }
}
