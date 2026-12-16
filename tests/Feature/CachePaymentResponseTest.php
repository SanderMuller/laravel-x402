<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use X402\Facilitator\FacilitatorClient;
use X402\Laravel\Facades\X402;
use X402\Laravel\Http\Middleware\RequirePayment;
use X402\Laravel\Tests\Stubs\StubFacilitator;
use X402\Server\PaymentResponseCache;

it('registers the x402.cache middleware alias', function (): void {
    $router = $this->app->make(Router::class);

    expect($router->getMiddleware())->toHaveKey('x402.cache');
});

it('binds PaymentResponseCache as a singleton', function (): void {
    $a = $this->app->make(PaymentResponseCache::class);
    $b = $this->app->make(PaymentResponseCache::class);

    expect($a)->toBeInstanceOf(PaymentResponseCache::class)
        ->and($b)->toBe($a);
});

it('replays the cached response when the same signed header arrives twice', function (): void {
    $fake = X402::fake();

    Route::middleware(['x402.cache', (string) RequirePayment::using('0.01')])
        ->get('/cached',
            // Different timestamp each call so a non-cached re-run would
            // produce a new body. If cache works, body stays identical.
            fn (): array => ['t' => microtime(true)]);

    $header = paymentHeader();

    $first = $this->withHeader('PAYMENT-SIGNATURE', $header)->get('/cached');
    expect($first->getStatusCode())->toBe(200);

    $second = $this->withHeader('PAYMENT-SIGNATURE', $header)->get('/cached');
    expect($second->getStatusCode())->toBe(200)
        ->and($second->getContent())
        ->toBe($first->getContent());

    // Settlement happened exactly once — second call short-circuited
    // inside PaymentResponseCache before the facilitator was reached.
    expect($fake->verifyCalls())->toHaveCount(1)
        ->and($fake->settleCalls())->toHaveCount(1);
});

it('forge guard — same (network, from, nonce) tuple but different signature bytes does not replay', function (): void {
    $this->app->instance(FacilitatorClient::class, new StubFacilitator());

    Route::middleware(['x402.cache', (string) RequirePayment::using('0.01')])
        ->get('/forge', fn (): string => 'paid-content');

    // Same (network, from, nonce) tuple, different signature bytes — this is
    // the on-chain-observable replay an attacker could mount without binding
    // the cache key to the raw header bytes.
    $nonce = ['nonce' => '0x' . bin2hex(random_bytes(32))];
    $genuine = paymentHeader('0xgenuine' . bin2hex(random_bytes(16)), $nonce);
    $forged = paymentHeader('0xforged' . bin2hex(random_bytes(16)), $nonce);

    $first = $this->withHeader('PAYMENT-SIGNATURE', $genuine)->get('/forge');
    expect($first->getStatusCode())->toBe(200);

    // The forged header has the same (network, from, nonce) public tuple
    // but different bytes. Cache must miss; PaymentEnforcer's nonce store
    // then rejects the duplicate authorization. Critically, the protected
    // body must NOT be returned — without this guard, an attacker who
    // observed the on-chain settlement could replay the cached "paid"
    // response without paying.
    $second = $this->withHeader('PAYMENT-SIGNATURE', $forged)->get('/forge');

    expect($second->getStatusCode())->not->toBe(200)
        ->and((string) $second->getContent())->not->toContain('paid-content')
        ->and(challengeOf($second)['error'])->toContain('replay');
});

it('does not give the page again for a payment without the retry token', function (): void {
    X402::fake();
    Route::middleware(['x402.cache', (string) RequirePayment::using('0.01')])->get('/public', fn (): string => 'paid-content');

    // All of this payment is public on chain after the settlement.
    $payment = (array) json_decode((string) base64_decode(paymentHeader(), true), true);
    unset($payment['extensions']);
    $header = base64_encode(json_encode($payment, JSON_THROW_ON_ERROR));

    $this->withHeader('PAYMENT-SIGNATURE', $header)->get('/public')->assertOk()->assertSee('paid-content');
    $this->withHeader('PAYMENT-SIGNATURE', $header)->get('/public')->assertBadRequest()->assertDontSee('paid-content');
});

it('does not cache 402 responses', function (): void {
    $this->app->instance(FacilitatorClient::class, new StubFacilitator(verifyOk: false));

    Route::middleware(['x402.cache', (string) RequirePayment::using('0.01')])
        ->get('/rejected', fn (): string => 'should-never-render');

    $header = paymentHeader();

    $first = $this->withHeader('PAYMENT-SIGNATURE', $header)->get('/rejected');
    expect($first->getStatusCode())->toBe(402);

    // A cached answer would be the same 402. The payment now reaches the
    // enforcer again, which refuses a payment that it has seen.
    $this->withHeader('PAYMENT-SIGNATURE', $header)->get('/rejected')->assertBadRequest();
});

it('passes through unaffected when the route has no payment header', function (): void {
    Route::middleware('x402.cache')->get('/free', fn (): string => 'open');

    expect($this->get('/free')->getStatusCode())->toBe(200);
});

it('gives a charged buyer the page and logs an error when the cache write fails', function (): void {
    $log = Log::spy();
    Cache::extend('full', fn () => Cache::repository(new class extends ArrayStore {
        public function put($key, $value, $seconds): bool
        {
            return false;
        }
    }));
    config()->set('cache.stores.full', ['driver' => 'full']);
    config()->set('x402.response_cache.cache_store', 'full');

    $fake = X402::fake();
    Route::get('/report', fn (): string => 'paid content')->middleware(['x402.cache', 'x402:0.01']);

    $this->get('/report', ['PAYMENT-SIGNATURE' => paymentHeader()])->assertOk()->assertContent('paid content');

    expect($fake->settleCalls())->toHaveCount(1);
    $log->shouldHaveReceived('error')->once()->with(Mockery::pattern('/could not cache a paid response/'), Mockery::any());
});

it('named-route cache scoping shares hits across query-string variants', function (): void {
    $fake = X402::fake();

    Route::middleware(['x402.cache', (string) RequirePayment::using('0.01')])
        ->get('/named', fn (): array => ['t' => microtime(true)])
        ->name('cache.named');

    $header = paymentHeader();

    // Same PAYMENT-SIGNATURE, same named route, different query strings — the
    // resourceResolver default keys off Route::current()->getName(), so
    // both retries collapse to the same cache scope.
    $first = $this->withHeader('PAYMENT-SIGNATURE', $header)->get('/named?ref=a');
    expect($first->getStatusCode())->toBe(200);

    $second = $this->withHeader('PAYMENT-SIGNATURE', $header)->get('/named?ref=b');
    expect($second->getStatusCode())->toBe(200)
        ->and($second->getContent())
        ->toBe($first->getContent())
        ->and($fake->settleCalls())
        ->toHaveCount(1);
});

it('unnamed routes fall back to the URI path for cache scoping', function (): void {
    $fake = X402::fake();

    Route::middleware(['x402.cache', (string) RequirePayment::using('0.01')])
        ->get('/unnamed', fn (): array => ['t' => microtime(true)]);

    $header = paymentHeader();

    $first = $this->withHeader('PAYMENT-SIGNATURE', $header)->get('/unnamed');
    $second = $this->withHeader('PAYMENT-SIGNATURE', $header)->get('/unnamed');

    expect($second->getContent())->toBe($first->getContent())
        ->and($fake->settleCalls())
        ->toHaveCount(1);
});

it('replays a response until the configured TTL ends', function (): void {
    config()->set('x402.response_cache.ttl', 30);
    X402::fake();
    Route::get('/report', fn (): string => 'paid content')->middleware(['x402.cache', 'x402:0.01']);
    $payment = ['PAYMENT-SIGNATURE' => paymentHeader()];

    $this->get('/report', $payment)->assertOk();
    $this->travel(29)->seconds();
    $this->get('/report', $payment)->assertOk();
    $this->travel(2)->seconds();
    $this->get('/report', $payment)->assertBadRequest();
});
