<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use X402\Laravel\Events\PaymentPending;
use X402\Laravel\Events\PaymentRejected;
use X402\Laravel\Events\PaymentSettled;
use X402\Laravel\Http\Middleware\RequirePayment;
use X402\Laravel\Models\Payment;
use X402\Laravel\Tests\Stubs\RecordingFacilitatorHttp;
use X402\Laravel\X402ServiceProvider;

beforeEach(function (): void {
    $this->facilitatorHttp = new RecordingFacilitatorHttp();
    $this->app->instance(ClientInterface::class, $this->facilitatorHttp);

    Route::middleware((string) RequirePayment::using('0.01'))->get('/premium', fn (): string => 'paid content');

    (include __DIR__ . '/../../database/migrations/2026_01_01_000000_create_x402_payments_table.php')->up();
    enableHistory();
});

afterEach(function (): void {
    (include __DIR__ . '/../../database/migrations/2026_01_01_000000_create_x402_payments_table.php')->down();
});

function enableHistory(?string $queue = null): void
{
    config()->set('x402.history.enabled', true);
    config()->set('x402.history.queue', $queue);

    // The provider registers the listener at boot, which already happened.
    Event::forget(PaymentSettled::class);
    Event::forget(PaymentPending::class);
    Event::forget(PaymentRejected::class);
    new X402ServiceProvider(app())->boot();
}

function settlementPending(): Response
{
    return new Response(200, [], '{"success":false,"errorReason":"settlement_pending","transaction":"0xslow","network":"eip155:8453","payer":"0xpayer"}');
}

it('lets a buyer send the same payment again after a facilitator error', function (): void {
    $this->facilitatorHttp->settleAnswers = [new Response(503)];
    $payment = ['PAYMENT-SIGNATURE' => paymentHeader()];

    $this->get('/premium', $payment)->assertServerError();
    $this->get('/premium', $payment)->assertOk()->assertSee('paid content');

    expect(array_column($this->facilitatorHttp->calls, 'path'))->toBe(['verify', 'settle', 'settle']);

    // The payment is finished now, so it cannot buy the content again.
    $this->get('/premium', $payment)->assertBadRequest();
});

it('answers 202 while a settlement is pending and serves the content when it confirms', function (): void {
    // php-x402 asks twice before it reports a settlement as pending.
    $this->facilitatorHttp->settleAnswers = [settlementPending(), settlementPending()];
    $payment = ['PAYMENT-SIGNATURE' => paymentHeader()];

    $this->get('/premium', $payment)
        ->assertAccepted()
        ->assertJson(['status' => 'pending', 'transaction' => '0xslow']);
    $this->get('/premium', $payment)->assertOk()->assertSee('paid content');
});

it('answers 202 for as long as the settlement is pending', function (): void {
    Event::fake([PaymentPending::class]);
    $this->facilitatorHttp->settleAnswers = array_map(settlementPending(...), range(1, 6));
    $payment = ['PAYMENT-SIGNATURE' => paymentHeader()];

    $this->get('/premium', $payment)->assertAccepted();
    $this->get('/premium', $payment)->assertAccepted();
    $this->get('/premium', $payment)->assertAccepted();
    Event::assertDispatchedTimes(PaymentPending::class, 3);

    $this->get('/premium', $payment)->assertOk()->assertSee('paid content');
});

it('remembers payments in the configured cache store', function (): void {
    config()->set('cache.stores.payments', ['driver' => 'array']);
    config()->set('x402.replay.cache_store', 'payments');

    $this->facilitatorHttp->settleAnswers = [new Response(503)];
    $payment = ['PAYMENT-SIGNATURE' => paymentHeader()];

    $this->get('/premium', $payment)->assertServerError();
    Cache::flush();
    $this->get('/premium', $payment)->assertOk();
    Cache::flush();
    $this->get('/premium', $payment)->assertBadRequest();
});

it('does not let a pending payment buy another page with the same path', function (string $paidFor, string $other): void {
    Route::get('/report', fn (): string => 'report')->middleware('x402:0.01');
    $this->facilitatorHttp->settleAnswers = [settlementPending(), settlementPending()];
    $payment = ['PAYMENT-SIGNATURE' => paymentHeader()];

    $this->get($paidFor, $payment)->assertAccepted();
    $this->get($other, $payment)->assertBadRequest();
    $this->get($paidFor, $payment)->assertOk()->assertSee('report');
})->with([
    'another query' => ['http://localhost/report?size=small', 'http://localhost/report?size=large'],
    'another host' => ['http://one.test/report', 'http://two.test/report'],
]);

it('records a payment that settles after a facilitator error as one settled row', function (): void {
    $this->facilitatorHttp->settleAnswers = [new Response(503)];
    $payment = ['PAYMENT-SIGNATURE' => paymentHeader()];

    $this->get('/premium', $payment)->assertServerError();
    expect(Payment::query()->sole()->status)->toBe('rejected');

    $this->get('/premium', $payment)->assertOk();
    expect(Payment::query()->sole())
        ->status->toBe('settled')
        ->transaction->toBe('0xtx')
        ->reason->toBeNull();
});

it('records a pending payment with its transaction, and as settled once it confirms', function (?string $queue): void {
    enableHistory($queue);
    $this->facilitatorHttp->settleAnswers = [settlementPending(), settlementPending()];
    $payment = ['PAYMENT-SIGNATURE' => paymentHeader()];

    $this->get('/premium', $payment)->assertAccepted();
    expect(Payment::query()->sole())
        ->status->toBe('pending')
        ->transaction->toBe('0xslow')
        ->payer->toBe('0xpayer')
        ->settled_at->toBeNull();

    $this->get('/premium', $payment)->assertOk();
    expect(Payment::query()->sole())
        ->status->toBe('settled')
        ->settled_at->not->toBeNull();
})->with(['sync' => [null], 'queued' => ['payments']]);

it('keeps a pending row until the transaction itself fails', function (string $answer, string $status): void {
    $this->facilitatorHttp->settleAnswers = [settlementPending(), settlementPending(), new Response(200, [], $answer)];
    $payment = ['PAYMENT-SIGNATURE' => paymentHeader()];

    $this->get('/premium', $payment)->assertAccepted();
    $this->get('/premium', $payment);

    expect(Payment::query()->sole()->status)->toBe($status);
})->with([
    'the facilitator forgot the payment' => ['{"success":false,"errorReason":"nonce_already_used","transaction":""}', 'pending'],
    'the facilitator sends no answer' => ['not json', 'pending'],
    'the transaction failed' => ['{"success":false,"errorReason":"transaction_failed","transaction":"0xSLOW"}', 'rejected'],
]);

it('dispatches PaymentPending and not PaymentRejected for a pending settlement', function (): void {
    Event::fake([PaymentPending::class, PaymentRejected::class, PaymentSettled::class]);
    $this->facilitatorHttp->settleAnswers = [settlementPending(), settlementPending()];

    $this->get('/premium', ['PAYMENT-SIGNATURE' => paymentHeader()])->assertAccepted();

    Event::assertDispatched(PaymentPending::class, fn (PaymentPending $event): bool => $event->result->transaction === '0xslow'
        && $event->resource === 'http://localhost/premium');
    Event::assertNotDispatched(PaymentRejected::class);
    Event::assertNotDispatched(PaymentSettled::class);
});
