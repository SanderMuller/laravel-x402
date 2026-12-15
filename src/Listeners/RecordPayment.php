<?php

declare(strict_types=1);

namespace X402\Laravel\Listeners;

use Closure;
use Throwable;
use X402\Laravel\Events\PaymentPending;
use X402\Laravel\Events\PaymentRejected;
use X402\Laravel\Events\PaymentSettled;
use X402\Laravel\Exceptions\PaymentListenerException;

/**
 * Sync listener — writes a row to `x402_payments` for every settled,
 * pending or rejected payment.
 *
 * Auto-registered by `X402ServiceProvider` when
 * `config('x402.history.enabled')` is true and `config('x402.history.queue')`
 * is null. Switch to {@see RecordPaymentQueued} by setting
 * `X402_HISTORY_QUEUE` to a queue name.
 *
 * A failed write is reported, not thrown: it must not change what the buyer
 * gets, or stop the listeners that come after this one.
 */
final class RecordPayment
{
    use RecordsPayments;

    public function handleSettled(PaymentSettled $event): void
    {
        $this->reportFailure($event, fn () => $this->recordSettled($event));
    }

    public function handlePending(PaymentPending $event): void
    {
        $this->reportFailure($event, fn () => $this->recordPending($event));
    }

    public function handleRejected(PaymentRejected $event): void
    {
        $this->reportFailure($event, fn () => $this->recordRejected($event));
    }

    /**
     * @param  Closure(): void  $write
     */
    private function reportFailure(PaymentSettled|PaymentPending|PaymentRejected $event, Closure $write): void
    {
        try {
            $write();
        } catch (Throwable $throwable) {
            report(new PaymentListenerException($event, $throwable));
        }
    }
}
