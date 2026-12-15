<?php

declare(strict_types=1);

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use X402\Laravel\Events\PaymentPending;
use X402\Laravel\Events\PaymentSettled;
use X402\Laravel\Exceptions\PaymentListenerException;
use X402\Laravel\Tests\Stubs\RecordingFacilitatorHttp;
use X402\Laravel\X402ServiceProvider;

beforeEach(function (): void {
    $this->facilitatorHttp = new RecordingFacilitatorHttp();
    $this->app->instance(ClientInterface::class, $this->facilitatorHttp);

    Route::middleware('x402:0.01')->get('/premium', fn (): string => 'paid content');
    Exceptions::fake();
});

/**
 * Payment history without its table, so that every write fails.
 */
function enableBrokenHistory(?string $queue = null): void
{
    config()->set('x402.history.enabled', true);
    config()->set('x402.history.queue', $queue);
    new X402ServiceProvider(app())->boot();
}

it('serves a paid request and reports the payment when the history fails', function (): void {
    enableBrokenHistory();
    $appListenerRan = false;
    Event::listen(PaymentSettled::class, function () use (&$appListenerRan): void {
        $appListenerRan = true;
    });
    $nonce = '0x' . str_repeat('a', 64);

    $this->get('/premium', ['PAYMENT-SIGNATURE' => paymentHeader(authorization: ['nonce' => $nonce])])
        ->assertOk()
        ->assertSee('paid content');

    expect($appListenerRan)->toBeTrue();
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (PaymentListenerException $exception): bool => str_contains($exception->getMessage(), 'x402_payments')
        && $exception->context() === ['x402_payment' => [
            'event' => 'PaymentSettled',
            'resource' => 'http://localhost/premium',
            'transaction' => '0xtx',
            'nonce' => $nonce,
            'payer' => '0xpayer',
            'pay_to' => '0x000000000000000000000000000000000000beef',
            'amount' => '10000',
            'asset' => '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913',
            'network' => 'eip155:84532',
        ]]);
});

it('serves a paid request when the history cannot reach its queue', function (): void {
    enableBrokenHistory(queue: 'payments');
    config()->set('queue.default', 'missing');

    $this->get('/premium', ['PAYMENT-SIGNATURE' => paymentHeader()])->assertOk();

    Exceptions::assertReported(PaymentListenerException::class);
});

it('serves a paid request when a listener of the app fails', function (Throwable $failure): void {
    Event::listen(PaymentSettled::class, fn () => throw $failure);

    $this->get('/premium', ['PAYMENT-SIGNATURE' => paymentHeader()])->assertOk()->assertSee('paid content');

    Exceptions::assertReported(fn (PaymentListenerException $exception): bool => $exception->getPrevious() === $failure);
})->with([
    'an error' => fn (): Throwable => new RuntimeException('listener failed'),
    'an exception that Laravel does not report' => fn (): Throwable => new ModelNotFoundException(),
]);

it('serves a paid request when the failure cannot be reported', function (): void {
    Event::listen(PaymentSettled::class, fn () => throw new RuntimeException('listener failed'));
    $this->mock(ExceptionHandler::class)->shouldReceive('report')->once()->andThrow(new RuntimeException('disk is full'));
    $log = tempnam(sys_get_temp_dir(), 'x402');
    $previousLog = ini_set('error_log', $log);

    try {
        $this->get('/premium', ['PAYMENT-SIGNATURE' => paymentHeader()])->assertOk()->assertSee('paid content');

        expect(file_get_contents($log))->toContain('listener failed', '"transaction":"0xtx"');
    } finally {
        ini_set('error_log', $previousLog);
        File::delete($log);
    }
});

it('keeps a pending payment when a listener fails', function (): void {
    $pending = fn (): Response => new Response(200, [], '{"success":false,"errorReason":"settlement_pending","transaction":"0xslow","network":"eip155:8453"}');
    $this->facilitatorHttp->settleAnswers = [$pending(), $pending()];
    Event::listen(PaymentPending::class, fn () => throw new RuntimeException('listener failed'));
    $payment = ['PAYMENT-SIGNATURE' => paymentHeader()];

    $this->get('/premium', $payment)->assertAccepted()->assertJson(['transaction' => '0xslow']);
    $this->get('/premium', $payment)->assertOk();

    Exceptions::assertReportedCount(1);
});

it('answers 402 to a refused payment when the history fails', function (): void {
    enableBrokenHistory();
    $this->facilitatorHttp->settleAnswers = [new Response(200, [], '{"success":false,"errorReason":"insufficient_funds","transaction":""}')];

    $this->get('/premium', ['PAYMENT-SIGNATURE' => paymentHeader()])->assertPaymentRequired();

    Exceptions::assertReported(fn (PaymentListenerException $exception): bool => $exception->context()['x402_payment']['event'] === 'PaymentRejected');
});
