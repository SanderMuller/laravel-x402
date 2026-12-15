<?php

declare(strict_types=1);

namespace X402\Laravel\Events;

use X402\Facilitator\SettleResult;
use X402\Protocol\PaymentRequired;
use X402\Protocol\PaymentSignature;

/**
 * The facilitator accepted the payment, but the settlement is not confirmed
 * yet. The buyer got a 202 and no content, and may still be charged.
 *
 * Fires again when the buyer sends the payment again and it is still pending.
 * {@see PaymentSettled} fires when the buyer sends it again after it confirmed.
 * If the buyer never comes back, no other event follows.
 */
final readonly class PaymentPending
{
    /**
     * @param  SettleResult  $result  Has the transaction when the facilitator already sent it, and always a `tracker`.
     * @param  array<string, mixed>  $context  Captured at dispatch time via `X402::capturePaymentContext()` — survives queue serialisation.
     */
    public function __construct(
        public SettleResult $result,
        public string $resource,
        public ?PaymentRequired $challenge = null,
        public ?PaymentSignature $signature = null,
        public array $context = [],
    ) {}
}
