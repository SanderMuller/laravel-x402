<?php

declare(strict_types=1);

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Psr\Http\Client\ClientInterface;
use X402\Laravel\Tests\Stubs\RecordingFacilitatorHttp;

beforeEach(function (): void {
    $this->facilitatorHttp = new RecordingFacilitatorHttp();
    $this->app->instance(ClientInterface::class, $this->facilitatorHttp);
    $this->facilitatorPaths = fn (): array => array_column($this->facilitatorHttp->calls, 'path');

    Route::get('/login', fn (): string => 'log in')->name('login');
});

it('does not charge for a page that fails', function (Closure $page, int $status): void {
    Route::post('/premium', $page)->middleware('x402:0.01');

    $this->post('/premium', [], ['PAYMENT-SIGNATURE' => paymentHeader()])
        ->assertStatus($status)
        ->assertHeaderMissing('PAYMENT-RESPONSE');

    expect(($this->facilitatorPaths)())->toBe(['verify']);
})->with([
    'not found' => [fn () => abort(404), 404],
    'broken' => [fn () => throw new RuntimeException('page is broken'), 500],
    'an error answer' => [fn () => response('no stock', 409), 409],
    // Without `Accept: application/json`, Laravel redirects instead of answering 422 or 401.
    'invalid input' => [fn (Request $request) => $request->validate(['size' => ['required']]), 302],
    'not logged in' => [fn () => throw new AuthenticationException(), 302],
]);

it('charges for a redirect that the page chose', function (Closure $page): void {
    Route::post('/premium', $page)->middleware('x402:0.01');

    $this->post('/premium', [], ['PAYMENT-SIGNATURE' => paymentHeader()])
        ->assertRedirect('https://cdn.test/signed')
        ->assertHeader('PAYMENT-RESPONSE');

    expect(($this->facilitatorPaths)())->toBe(['verify', 'settle']);
})->with([
    'returned' => [fn (): RedirectResponse => redirect('https://cdn.test/signed')],
    'thrown' => [fn () => throw new HttpResponseException(redirect('https://cdn.test/signed'))],
]);

it('accepts the same payment again after the page failed', function (): void {
    Route::get('/report', function (): string {
        abort_unless(config()->boolean('app.report_ready'), 503);

        return 'report';
    })->middleware('x402:0.01');
    $payment = ['PAYMENT-SIGNATURE' => paymentHeader()];

    config()->set('app.report_ready', false);
    $this->get('/report', $payment)->assertServiceUnavailable();
    config()->set('app.report_ready', true);
    $this->get('/report', $payment)->assertOk()->assertSee('report');

    expect(($this->facilitatorPaths)())->toBe(['verify', 'verify', 'settle']);
});

it('tells the controller who pays', function (): void {
    Route::get('/premium', fn (Request $request): string => 'for ' . $request->x402Verify()?->payer)->middleware('x402:0.01');
    Route::get('/free', fn (Request $request): string => var_export($request->x402Verify(), true));

    $this->get('/premium', ['PAYMENT-SIGNATURE' => paymentHeader()])->assertSee('for 0xpayer');
    $this->get('/free')->assertSee('NULL');
});
