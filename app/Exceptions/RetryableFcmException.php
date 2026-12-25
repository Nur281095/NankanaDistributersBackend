<?php

namespace App\Exceptions;

use Illuminate\Http\Client\Response;
use RuntimeException;

class RetryableFcmException extends RuntimeException
{
    public function __construct(string $message, public readonly int $retryAfter = 10)
    {
        parent::__construct($message);
    }

    public static function fromResponse(Response $response): self
    {
        $header = trim($response->header('Retry-After'));
        $retryAfter = ctype_digit($header)
            ? (int) $header
            : (strtotime($header) ?: 0) - now()->timestamp;
        $minimumDelay = $response->status() === 429 ? 60 : 10;

        return new self('Transient Firebase HTTP error '.$response->status().'.', max($minimumDelay, $retryAfter));
    }
}
