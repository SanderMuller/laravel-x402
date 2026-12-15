<?php

declare(strict_types=1);

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use X402\Facilitator\SettleResult;
use X402\Laravel\Events\PaymentPending;
use X402\Laravel\Events\PaymentRejected;
use X402\Laravel\Events\PaymentSettled;
use X402\Laravel\Exceptions\PaymentListenerException;
use X402\Laravel\Facades\X402;
use X402\Laravel\Listeners\RecordPayment;
use X402\Laravel\Listeners\RecordPaymentQueued;
use X402\Laravel\Models\Payment;
use X402\Laravel\X402ServiceProvider;
use X402\Protocol\PaymentRequired;
use X402\Protocol\PaymentSignature;

beforeEach(function (): void {
    $this->app->make(Repository::class)->set('x402.history.enabled', true);

    $migration = include __DIR__ . '/../../database/migrations/2026_01_01_000000_create_x402_payments_table.php';
    $migration->up();

    // The provider's boot() ran *before* we flipped enabled — re-register the
    // listener now so the test gets the wiring it would in real usage.
    $events = $this->app->make(Dispatcher::class);
    $events->listen(PaymentSettled::class, [RecordPayment::class, 'handleSettled']);
    $events->listen(PaymentPending::class, [RecordPayment::class, 'handlePending']);
    $events->listen(PaymentRejected::class, [RecordPayment::class, 'handleRejected']);
});

afterEach(function (): void {
    $migration = include __DIR__ . '/../../database/migrations/2026_01_01_000000_create_x402_payments_table.php';
    $migration->down();
});

function recordPaymentChallenge(): PaymentRequired
{
    return new PaymentRequired(
        scheme: 'exact',
        network: 'eip155:8453',
        amount: '10000',
        asset: '0xasset',
        payTo: '0xrecipient',
        resource: 'https://example.test/premium',
    );
}

function recordPaymentSignature(string $nonce, string $from = '0xpayer'): PaymentSignature
{
    return new PaymentSignature(
        scheme: 'exact',
        network: 'eip155:8453',
        payload: [
            'authorization' => [
                'from' => $from,
                'nonce' => $nonce,
                'validBefore' => 99999999999,
            ],
        ],
    );
}

it('settled event writes a row with the right columns', function (): void {
    $nonce = '0x' . str_repeat('a', 64);

    event(new PaymentSettled(
        result: new SettleResult(
            success: true,
            transaction: '0xtxhash',
            network: 'eip155:8453',
            payer: '0xpayer',
            amount: '10000',
        ),
        resource: 'https://example.test/premium',
        challenge: recordPaymentChallenge(),
        signature: recordPaymentSignature($nonce),
        context: ['tenant_id' => 't42'],
    ));

    /** @var Payment $row */
    $row = Payment::settled()->firstOrFail();

    expect($row->payer)->toBe('0xpayer')
        ->and($row->pay_to)
        ->toBe('0xrecipient')
        ->and($row->amount)
        ->toBe('10000')
        ->and($row->transaction)
        ->toBe('0xtxhash')
        ->and($row->nonce)
        ->toBe($nonce)
        ->and($row->meta)
        ->toBe(['tenant_id' => 't42'])
        ->and($row->settled_at)->not->toBeNull();
});

it('shortens a URL that is too long for the column', function (PaymentSettled|PaymentPending|PaymentRejected $event): void {
    event($event);

    expect(Payment::query()->sole()->resource)->toBe(mb_substr($event->resource, 0, 2048));
})->with(function (): array {
    $payment = [
        'resource' => 'https://example.test/premium?q=' . str_repeat('é', 3000),
        'challenge' => recordPaymentChallenge(),
        'signature' => recordPaymentSignature('0x' . str_repeat('9', 64)),
    ];

    return [
        'settled' => [new PaymentSettled(...$payment, result: new SettleResult(success: true, transaction: '0xtxhash', network: 'eip155:8453', payer: '0xpayer'))],
        'pending' => [new PaymentPending(...$payment, result: SettleResult::pending(tracker: '0xslow', network: 'eip155:8453', transaction: '0xslow'))],
        'rejected' => [new PaymentRejected(...$payment, reason: 'insufficient-funds')],
    ];
});

it('rejected event writes a row with reason and no transaction', function (): void {
    $nonce = '0x' . str_repeat('b', 64);

    event(new PaymentRejected(
        reason: 'insufficient-funds',
        resource: 'https://example.test/premium',
        challenge: recordPaymentChallenge(),
        signature: recordPaymentSignature($nonce),
        context: ['tenant_id' => 't42'],
    ));

    /** @var Payment $row */
    $row = Payment::rejected()->firstOrFail();

    expect($row->reason)->toBe('insufficient-funds')
        ->and($row->transaction)
        ->toBeNull()
        ->and($row->nonce)
        ->toBe($nonce)
        ->and($row->settled_at)
        ->toBeNull();
});

it('dedup on retry — same nonce updates instead of inserting twice', function (): void {
    $nonce = '0x' . str_repeat('c', 64);

    $settle = fn () => event(new PaymentSettled(
        result: new SettleResult(success: true, transaction: '0xtxhash', network: 'eip155:8453', payer: '0xpayer'),
        resource: 'https://example.test/premium',
        challenge: recordPaymentChallenge(),
        signature: recordPaymentSignature($nonce),
    ));

    $settle();
    $settle();

    expect(Payment::query()->count())->toBe(1);
});

it('keeps a settled row when an older event for the same nonce arrives later', function (): void {
    $nonce = '0x' . str_repeat('d', 64);
    $payment = [
        'resource' => 'https://example.test/premium',
        'challenge' => recordPaymentChallenge(),
        'signature' => recordPaymentSignature($nonce),
    ];

    event(new PaymentSettled(...$payment, result: new SettleResult(success: true, transaction: '0xreplaced', network: 'eip155:8453', payer: '0xpayer')));
    event(new PaymentPending(...$payment, result: SettleResult::pending(tracker: '0xslow', network: 'eip155:8453', transaction: '0xslow')));
    event(new PaymentRejected(...$payment, reason: 'settle-error: timeout'));

    expect(Payment::query()->sole())
        ->status->toBe('settled')
        ->transaction->toBe('0xreplaced')
        ->reason->toBeNull();
});

it('keeps the row of another buyer who used the same nonce', function (PaymentSettled|PaymentPending|PaymentRejected $event): void {
    Exceptions::fake();
    $nonce = '0x' . str_repeat('e', 64);
    event(new PaymentPending(
        result: SettleResult::pending(tracker: '0xslow', network: 'eip155:8453', transaction: '0xslow'),
        resource: 'https://example.test/premium',
        challenge: recordPaymentChallenge(),
        signature: recordPaymentSignature($nonce),
    ));
    $row = Payment::query()->sole()->getAttributes();

    event($event);

    expect(Payment::query()->sole()->getAttributes())->toBe($row);
    Exceptions::assertReported(PaymentListenerException::class);
})->with(function (): array {
    $payment = [
        'resource' => 'https://example.test/premium',
        'challenge' => recordPaymentChallenge(),
        'signature' => recordPaymentSignature('0x' . str_repeat('e', 64), from: '0xother'),
    ];

    return [
        'settled' => [new PaymentSettled(...$payment, result: new SettleResult(success: true, transaction: '0xother', network: 'eip155:8453', payer: '0xother'))],
        'pending' => [new PaymentPending(...$payment, result: SettleResult::pending(tracker: '0xother', network: 'eip155:8453', transaction: '0xother'))],
        'rejected' => [new PaymentRejected(...$payment, reason: 'insufficient-funds')],
    ];
});

it('keeps a row that settles while an older event is being written', function (): void {
    $payment = [
        'resource' => 'https://example.test/premium',
        'challenge' => recordPaymentChallenge(),
        'signature' => recordPaymentSignature('0x' . str_repeat('f', 64)),
    ];
    event(new PaymentRejected(...$payment, reason: 'settle-error: timeout'));

    // Another queue worker writes between this worker's first read and its write.
    $isSettled = false;
    Payment::retrieved(function () use (&$isSettled): void {
        if (! $isSettled) {
            $isSettled = true;
            Payment::query()->toBase()->update(['status' => Payment::STATUS_SETTLED]);
        }
    });
    event(new PaymentPending(...$payment, result: SettleResult::pending(tracker: '0xslow', network: 'eip155:8453', transaction: '0xslow')));

    expect(Payment::query()->sole()->status)->toBe('settled');
});

it('records a pending payment after a facilitator error, and then its settlement', function (): void {
    $payment = [
        'resource' => 'https://example.test/premium',
        'challenge' => recordPaymentChallenge(),
        'signature' => recordPaymentSignature('0x' . str_repeat('b', 64), from: '0xabcdef'),
    ];
    event(new PaymentRejected(...$payment, reason: 'settle-error: timeout'));

    // A facilitator can write the buyer's address in other letter case.
    event(new PaymentPending(...$payment, result: SettleResult::pending(tracker: '0xslow', network: 'eip155:8453', payer: '0xABCDEF', transaction: '0xslow')));
    expect(Payment::query()->sole())
        ->status->toBe('pending')
        ->transaction->toBe('0xslow')
        ->reason->toBeNull();

    event(new PaymentSettled(...$payment, result: new SettleResult(success: true, transaction: '0xslow', network: 'eip155:8453', payer: '0xABCDEF')));
    expect(Payment::query()->sole()->status)->toBe('settled');
});

it('writes the history on the configured queue', function (): void {
    Queue::fake();
    config()->set('x402.history.queue', 'payments-low');
    new X402ServiceProvider(app())->boot();

    event(new PaymentSettled(
        result: new SettleResult(success: true, transaction: '0xtxhash', network: 'eip155:8453', payer: '0xpayer'),
        resource: 'https://example.test/premium',
        challenge: recordPaymentChallenge(),
        signature: recordPaymentSignature('0x' . str_repeat('d', 64)),
    ));

    Queue::assertPushedOn('payments-low', CallQueuedListener::class, fn (CallQueuedListener $job): bool => $job->class === RecordPaymentQueued::class);
});

it('full request flow — settle through middleware writes a payment row', function (): void {
    X402::fake();

    Route::middleware('x402:0.01,USDC,base')->get('/premium-history', fn (): string => 'ok');

    $this->withHeader('PAYMENT-SIGNATURE', paymentHeader())->get('/premium-history')->assertOk();

    expect(Payment::settled()->count())->toBe(1);
    /** @var Payment $row */
    $row = Payment::settled()->firstOrFail();
    expect($row->resource)->toBe('http://localhost/premium-history');
});

it('migration runs cleanly and creates the table', function (): void {
    expect(Schema::hasTable('x402_payments'))->toBeTrue();
});
