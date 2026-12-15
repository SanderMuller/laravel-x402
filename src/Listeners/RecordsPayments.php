<?php

declare(strict_types=1);

namespace X402\Laravel\Listeners;

use Closure;
use Illuminate\Support\Facades\Date;
use RuntimeException;
use X402\Facilitator\SettleResult;
use X402\Laravel\Events\PaymentPending;
use X402\Laravel\Events\PaymentRejected;
use X402\Laravel\Events\PaymentSettled;
use X402\Laravel\Listeners\Support\PaymentIdentity;
use X402\Laravel\Models\Payment;
use X402\Protocol\PaymentRequired;
use X402\Protocol\PaymentSignature;

/**
 * Shared write logic for {@see RecordPayment} (sync) and
 * {@see RecordPaymentQueued} (queued). Both listeners are `final`
 * concrete classes; this trait carries the row-building + idempotent-
 * upsert logic that would otherwise duplicate.
 *
 * A buyer can send an unfinished payment again, so one nonce can get several
 * events, and queued ones can arrive out of order. A row never goes back to
 * a state that says less about whether the buyer was charged.
 *
 * Async webhook path (see `inbound-async-settlement-webhook.md`) is
 * explicitly skipped: when the event arrives without a `challenge`
 * or `signature`, the writer returns early — webhook adopters wire
 * their own listener with row-lookup-by-nonce semantics.
 */
trait RecordsPayments
{
    protected function recordSettled(PaymentSettled $event): void
    {
        if (! $event->challenge instanceof PaymentRequired || ! $event->signature instanceof PaymentSignature) {
            return;
        }

        $identity = PaymentIdentity::fromSignature($event->signature, $event->result);

        $this->upsert($identity, [
            'status' => Payment::STATUS_SETTLED,
            'resource' => mb_substr($event->resource, 0, 2048),
            'payer' => $identity->from,
            'pay_to' => $event->challenge->payTo,
            'amount' => $event->result->amount ?? $event->challenge->amount,
            'asset' => $event->challenge->asset,
            'network' => $event->result->network !== '' ? $event->result->network : $event->challenge->network,
            'transaction' => $identity->transaction,
            'nonce' => $identity->nonce,
            'reason' => null,
            'extensions' => $event->result->extensions ?? [],
            'meta' => $event->context,
            'settled_at' => Date::now(),
        ], static fn (): bool => true);
    }

    protected function recordPending(PaymentPending $event): void
    {
        if (! $event->challenge instanceof PaymentRequired || ! $event->signature instanceof PaymentSignature) {
            return;
        }

        $identity = PaymentIdentity::fromSignature($event->signature, $event->result);

        $this->upsert($identity, [
            'status' => Payment::STATUS_PENDING,
            'resource' => mb_substr($event->resource, 0, 2048),
            'payer' => $identity->from,
            'pay_to' => $event->challenge->payTo,
            'amount' => $event->result->amount ?? $event->challenge->amount,
            'asset' => $event->challenge->asset,
            'network' => $event->result->network !== '' ? $event->result->network : $event->challenge->network,
            'transaction' => $identity->transaction,
            'nonce' => $identity->nonce,
            'reason' => null,
            'extensions' => $event->result->extensions ?? [],
            'meta' => $event->context,
            'settled_at' => null,
        ], static fn (Payment $row): bool => $row->status !== Payment::STATUS_SETTLED);
    }

    protected function recordRejected(PaymentRejected $event): void
    {
        if (! $event->challenge instanceof PaymentRequired || ! $event->signature instanceof PaymentSignature) {
            return;
        }

        $identity = PaymentIdentity::fromSignature($event->signature);

        $this->upsert($identity, [
            'status' => Payment::STATUS_REJECTED,
            'resource' => mb_substr($event->resource, 0, 2048),
            'payer' => $identity->from,
            'pay_to' => $event->challenge->payTo,
            'amount' => $event->challenge->amount,
            'asset' => $event->challenge->asset,
            'network' => $event->challenge->network,
            'transaction' => null,
            'nonce' => $identity->nonce,
            'reason' => mb_substr($event->reason, 0, 255),
            'extensions' => $event->signature->extensions ?? [],
            'meta' => $event->context,
            'settled_at' => null,
        ], static fn (Payment $row): bool => match ($row->status) {
            Payment::STATUS_SETTLED => false,
            // An error or "nonce already used" does not end a pending
            // settlement. Only a failure of its own transaction does.
            Payment::STATUS_PENDING => $event->result?->concludes(new SettleResult(
                success: false,
                transaction: $row->transaction ?? '',
                network: $row->network,
                payer: $row->payer ?? '',
            )) === true,
            default => true,
        });
    }

    /**
     * Idempotent upsert. One nonce is one payment, so its row wins: it can
     * exist without a transaction, or with another one. Without such a row,
     * the identity's key decides. Nonces are public and only unique per payer,
     * so a row of another payer is never replaced.
     *
     * A row with neither falls through to plain insert — accepted because
     * such rows can only originate from a facilitator dropping both
     * fields, which is operator-investigation territory.
     *
     * @param  array<string, mixed>  $attributes
     * @param  Closure(Payment): bool  $mayReplace  Whether the attributes may replace an existing row.
     */
    private function upsert(PaymentIdentity $identity, array $attributes, Closure $mayReplace): void
    {
        $key = $identity->key();

        $row = $identity->nonce === null ? null : Payment::query()->where('nonce', $identity->nonce)->first();
        $row ??= $key === null
            ? Payment::query()->create($attributes)
            : Payment::query()->firstOrCreate($key, $attributes);

        if ($row->wasRecentlyCreated) {
            return;
        }

        if ($identity->nonce !== null && $identity->from !== null && $row->payer !== null && strcasecmp($row->payer, $identity->from) !== 0) {
            throw new RuntimeException("Nonce {$identity->nonce} is already recorded for payer {$row->payer}, so the payment of {$identity->from} is not recorded.");
        }

        $row->getConnection()->transaction(static function () use ($row, $attributes, $mayReplace): void {
            // Another queue worker can have changed the row since it was read.
            $current = Payment::lockForUpdate()->findOrFail($row->id);

            if ($mayReplace($current)) {
                $current->update($attributes);
            }
        });
    }
}
