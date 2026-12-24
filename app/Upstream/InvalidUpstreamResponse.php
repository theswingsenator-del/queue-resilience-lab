<?php

namespace App\Upstream;

use RuntimeException;

/**
 * Thrown by ProfileResponseParser when a 2xx body cannot be trusted as a profile. The $reason is a
 * stable machine code (e.g. likes_missing, ambiguous_format) used for logging and the failure row;
 * the message adds a short, secret-free detail.
 */
class InvalidUpstreamResponse extends RuntimeException
{
    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct($detail === '' ? $reason : "{$reason}: {$detail}");
    }
}
