<?php

namespace Walmart\Exceptions;

use Exception;
use Throwable;

class WalmartApiException extends Exception
{
    protected int $httpStatus;
    protected string $provider;
    protected array $context;

    public function __construct(
        string $message = 'Walmart API request failed.',
        int $httpStatus = 500,
        string $provider = 'walmart',
        array $context = [],
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $httpStatus, $previous);
        $this->httpStatus = $httpStatus;
        $this->provider = $provider;
        $this->context = $context;
    }

    public function getHttpStatus(): int
    {
        return $this->httpStatus;
    }

    public function getProvider(): string
    {
        return $this->provider;
    }

    public function getContext(): array
    {
        return $this->context;
    }
}
