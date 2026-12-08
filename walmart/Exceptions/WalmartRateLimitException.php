<?php

namespace Walmart\Exceptions;

use Throwable;

class WalmartRateLimitException extends WalmartApiException
{
    protected ?int $retryAfterSeconds;

    public function __construct(
        string $message = 'Walmart API rate limit exceeded.',
        ?int $retryAfterSeconds = null,
        string $provider = 'walmart',
        array $context = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, 429, $provider, $context, $previous);
        $this->retryAfterSeconds = $retryAfterSeconds;
    }

    public function getRetryAfterSeconds(): ?int
    {
        return $this->retryAfterSeconds;
    }
}
