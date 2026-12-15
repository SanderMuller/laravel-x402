<?php

declare(strict_types=1);

namespace X402\Laravel\Events;

/**
 * Fired by the `Http::withX402()` macro after it signed a payment, just
 * before it sends the request again with the payment header
 * (`PAYMENT-SIGNATURE` on v2, `X-PAYMENT` on v1). It does not prove that the
 * upstream received or settled the payment.
 *
 * `$context` is whatever the caller threaded through
 * `Http::withX402($privateKey, $context)` — typically a tenant id,
 * job id, or correlation hash so listeners can attribute outbound
 * spend back to its origin.
 */
final readonly class OutboundPaymentSent
{
    public function __construct(
        public string $url,
        public string $amount,
        public string $asset,
        public string $network,
        public string $payTo,
        public mixed $context = null,
    ) {}
}
