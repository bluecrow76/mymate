<?php

namespace App\Services\AsLookup;

use RuntimeException;

/** An AS list that couldn't be fetched or isn't fit to use. The message is shown to the admin. */
class AsListException extends RuntimeException
{
    /** @param bool $rejected a file arrived, but it was not used */
    public function __construct(string $message, public readonly bool $rejected = false)
    {
        parent::__construct($message);
    }
}
