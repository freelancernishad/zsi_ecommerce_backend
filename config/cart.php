<?php

return [
    // Hard per-line quantity cap, enforced in cart, checkout, POS and
    // admin manual orders alike. Continue-selling does not bypass it.
    'max_quantity' => 1000,

    // Server subtotal ceiling; anything above is rejected as invalid
    // instead of overflowing order totals / payment amounts.
    'max_total' => 100000000,
];
