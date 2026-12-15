<?php

declare(strict_types=1);

namespace X402\Laravel\Listeners;

use Illuminate\Contracts\Queue\ShouldQueue;
use X402\Laravel\Events\PaymentPending;
use X402\Laravel\Events\PaymentRejected;
use X402\Laravel\Events\PaymentSettled;

/**
 * Queued counterpart to {@see RecordPayment}. Picked at boot when
 * `config('x402.history.queue')` resolves to a non-empty queue name.
 */
final class RecordPaymentQueued implements ShouldQueue
{
    use RecordsPayments;

    /**
     * Not a property that a constructor sets: Laravel reads the queue from an
     * instance that it makes without the constructor.
     */
    public function viaQueue(): string
    {
        return config()->string('x402.history.queue');
    }

    public function handleSettled(PaymentSettled $event): void
    {
        $this->recordSettled($event);
    }

    public function handlePending(PaymentPending $event): void
    {
        $this->recordPending($event);
    }

    public function handleRejected(PaymentRejected $event): void
    {
        $this->recordRejected($event);
    }
}
