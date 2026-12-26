<?php

namespace App\Exceptions;

/** The customer agreed to another total than the one the server calculated. Nothing is saved. */
class OrderTotalChangedException extends \RuntimeException
{
    public function __construct(public readonly float $total)
    {
        parent::__construct('The total of your order has changed. Please check it and confirm again.');
    }
}
