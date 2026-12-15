<?php

declare(strict_types=1);

namespace X402\Laravel\Events;

/**
 * Fired by the `Http::withX402()` macro after a 402 challenge has been
 * countersigned and the request retried with the payment header
 * (`PAYMENT-SIGNATURE` on v2, `X-PAYMENT` on v1). The signature has been
 * sent — settlement may still be pending on the upstream side.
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
