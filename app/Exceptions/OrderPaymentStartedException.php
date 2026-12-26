<?php

namespace App\Exceptions;

/** The order already has a payment that succeeded or is still being processed: do not start another one. */
class OrderPaymentStartedException extends \RuntimeException
{
    public const PAID = 'already_paid';
    public const PROCESSING = 'payment_processing';

    /** $reason is one of the constants above; $paymentIntentId is the payment that was found, if known. */
    public function __construct(public readonly string $reason, public readonly ?string $paymentIntentId = null)
    {
        parent::__construct($reason === self::PAID
            ? 'This order has already been paid.'
            : 'A payment for this order is still being processed. Please wait a moment before trying again.');
    }
}
