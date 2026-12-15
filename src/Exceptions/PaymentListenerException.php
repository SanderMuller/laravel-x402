<?php

declare(strict_types=1);

namespace X402\Laravel\Exceptions;

use RuntimeException;
use Throwable;
use X402\Facilitator\SettleResult;
use X402\Laravel\Events\PaymentPending;
use X402\Laravel\Events\PaymentRejected;
use X402\Laravel\Events\PaymentSettled;
use X402\Laravel\Listeners\Support\PaymentIdentity;

/**
 * Reported, never thrown: a listener failed, and the buyer got the same
 * answer as without the failure.
 *
 * Wraps the listener's exception because Laravel does not report every
 * exception (`ModelNotFoundException`, for example), and because the log
 * entry needs the payment: after a failed history write it is the only record.
 */
final class PaymentListenerException extends RuntimeException
{
    public function __construct(
        private readonly PaymentSettled|PaymentPending|PaymentRejected $event,
        Throwable $failure,
    ) {
        parent::__construct(sprintf('A listener of %s failed: %s', class_basename($event), $failure->getMessage()), previous: $failure);
    }

    /**
     * Laravel adds this to the log entry.
     *
     * @return array{x402_payment: array{event: string, resource: string, transaction: ?string, nonce: ?string, payer: ?string, pay_to: ?string, amount: ?string, asset: ?string, network: ?string}}
     */
    public function context(): array
    {
        $event = $this->event;
        $identity = PaymentIdentity::fromSignature($event->signature, $event->result);
        $network = $event->result instanceof SettleResult && $event->result->network !== '' ? $event->result->network : null;

        return ['x402_payment' => [
            'event' => class_basename($event),
            'resource' => $event->resource,
            'transaction' => $identity->transaction,
            'nonce' => $identity->nonce,
            'payer' => $identity->from,
            'pay_to' => $event->challenge?->payTo,
            'amount' => $event->result->amount ?? $event->challenge?->amount,
            'asset' => $event->challenge?->asset,
            'network' => $network ?? $event->challenge?->network,
        ]];
    }
}
