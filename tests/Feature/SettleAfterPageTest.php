<?php

declare(strict_types=1);

use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Nyholm\Psr7\Response as PsrResponse;
use Psr\Http\Client\ClientInterface;
use Symfony\Component\HttpFoundation\Response;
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
    'the lowest error status' => [fn () => response('bad input', 400), 400],
    // Without `Accept: application/json`, Laravel redirects instead of answering 422 or 401.
    'invalid input' => [fn (Request $request) => $request->validate(['size' => ['required']]), 302],
    'not logged in' => [fn () => throw new AuthenticationException(), 302],
]);

it('charges for a redirect that the page chose', function (): void {
    Route::post('/premium', fn (): RedirectResponse => redirect('https://cdn.test/signed'))->middleware('x402:0.01');

    $this->post('/premium', [], ['PAYMENT-SIGNATURE' => paymentHeader()])
        ->assertRedirect('https://cdn.test/signed')
        ->assertHeader('PAYMENT-RESPONSE');

    expect(($this->facilitatorPaths)())->toBe(['verify', 'settle']);
});

it('charges for a redirect that a later middleware throws', function (): void {
    // The router keeps this exception on the response, as it does for a failure.
    $this->app->instance('cdn', new class {
        public function handle(): never
        {
            throw new HttpResponseException(redirect('https://cdn.test/signed'));
        }
    });
    Route::post('/premium', fn (): string => 'unused')->middleware(['x402:0.01', 'cdn']);

    $this->post('/premium', [], ['PAYMENT-SIGNATURE' => paymentHeader()])
        ->assertRedirect('https://cdn.test/signed')
        ->assertHeader('PAYMENT-RESPONSE');
});

it('does not load a paid file into memory', function (Closure $page): void {
    // The mime type check alone takes about 16 MB on PHP 8.6, so the file must be well over twice that.
    $size = 64 * 1024 * 1024;
    $file = tempnam(sys_get_temp_dir(), 'x402');
    File::put($file, str_repeat('a', $size));
    Route::get('/report', fn () => $page($file))->middleware('x402:0.01');

    try {
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $response = $this->get('/report', ['PAYMENT-SIGNATURE' => paymentHeader()])->assertOk()->assertHeader('PAYMENT-RESPONSE');

        expect(memory_get_peak_usage() - $before)->toBeLessThan($size / 2)
            ->and(strlen($response->streamedContent()))->toBe($size);
    } finally {
        File::delete($file);
    }
})->with([
    'file' => [fn (string $file): Response => response()->file($file)],
    'stream' => [fn (): Response => response()->stream(function (): void {
        for ($megabyte = 0; $megabyte < 64; ++$megabyte) {
            echo str_repeat('a', 1024 * 1024);
        }
    })],
]);

it('delivers a paid stream once more from the response cache', function (): void {
    Route::get('/report', fn (): Response => response()->streamDownload(fn () => print('report'), 'report.txt'))->middleware(['x402.cache', 'x402:0.01']);
    $payment = ['PAYMENT-SIGNATURE' => paymentHeader()];

    $this->get('/report', $payment)->assertOk()->assertDownload('report.txt')->assertStreamedContent('report');
    $this->get('/report', $payment)->assertOk()->assertDownload('report.txt')->assertContent('report');

    expect(($this->facilitatorPaths)())->toBe(['verify', 'settle']);
});

it('answers a refused settlement without the file', function (): void {
    $this->facilitatorHttp->settleAnswers = [new PsrResponse(200, [], '{"success":false,"errorReason":"insufficient_funds","transaction":""}')];
    Route::get('/report', fn (): Response => response()->download(__FILE__))->middleware('x402:0.01');

    $this->get('/report', ['PAYMENT-SIGNATURE' => paymentHeader()])
        ->assertPaymentRequired()
        ->assertHeaderMissing('Content-Disposition')
        ->assertContent('');
});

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
