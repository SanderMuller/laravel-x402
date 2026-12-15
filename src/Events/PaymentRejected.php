<?php

declare(strict_types=1);

namespace X402\Laravel\Events;

use X402\Facilitator\SettleResult;
use X402\Protocol\PaymentRequired;
use X402\Protocol\PaymentSignature;

final readonly class PaymentRejected
{
    /**
     * @param  array<string, mixed>  $context  Captured at dispatch time via `X402::capturePaymentContext()` — survives queue serialisation.
     * @param  SettleResult|null  $result  The facilitator's answer when the settlement failed. After a {@see PaymentPending}, the payment only failed if `$result?->concludes($pending->result)` is true: otherwise the pending transaction can still confirm.
     */
    public function __construct(
        public string $reason,
        public string $resource,
        public ?PaymentRequired $challenge = null,
        public ?PaymentSignature $signature = null,
        public array $context = [],
        public ?SettleResult $result = null,
    ) {}
}
