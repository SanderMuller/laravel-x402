<?php

declare(strict_types=1);
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use X402\Facilitator\FacilitatorClient;
use X402\Laravel\Events\OutboundPaymentSent;
use X402\Laravel\Facades\X402;
use X402\Laravel\Http\Middleware\RequirePayment;
use X402\Laravel\Tests\Stubs\StubFacilitator;

it('reads network slugs from config, allowing custom chains', function (): void {
    $this->app->instance(FacilitatorClient::class, new StubFacilitator());
    config()->set('x402.networks.zora', 'eip155:7777777');

    Route::middleware((string) RequirePayment::using('0.01', 'USDC', 'zora'))
        ->get('/zora', fn () => 'ok');

    $response = $this->get('/zora');
    $body = challengeOf($response);
    expect($body['accepts'][0]['network'])->toBe('eip155:7777777');
});

it('falls back to x402.network when the route-string macro omits the network arg', function (): void {
    config()->set('x402.network', 'eip155:7777777');
    $this->app->instance(FacilitatorClient::class, new StubFacilitator());

    Route::middleware('x402:0.01,USDC')->get('/no-net', fn () => 'ok');

    $body = challengeOf($this->get('/no-net'));
    expect($body['accepts'][0]['network'])->toBe('eip155:7777777');
});

it('falls back to x402.network on the bot route-string macro too', function (): void {
    config()->set('x402.network', 'eip155:7777777');
    $this->app->instance(FacilitatorClient::class, new StubFacilitator());

    Route::middleware('x402.bots:0.01,USDC')->get('/no-net-bot', fn () => 'ok');

    $body = challengeOf($this->withHeader('User-Agent', 'GPTBot/1.0')->get('/no-net-bot'));
    expect($body['accepts'][0]['network'])->toBe('eip155:7777777');
});

it('resolves asset address+decimals from config map by symbol', function (): void {
    $this->app->instance(FacilitatorClient::class, new StubFacilitator());

    config()->set('x402.assets.PYUSD', [
        'address' => '0x6c3ea9036406852006290770BEdFcAbA0e23A0e8',
        'decimals' => 6,
        'eip712' => ['name' => 'PayPal USD', 'version' => '1'],
    ]);

    Route::middleware((string) RequirePayment::using('0.50', 'PYUSD'))
        ->get('/pyusd', fn () => 'ok');

    $response = $this->get('/pyusd');
    $body = challengeOf($response);
    expect($body['accepts'][0]['asset'])->toBe('0x6c3ea9036406852006290770BEdFcAbA0e23A0e8');
});

it('rejects unknown asset symbols instead of silently using the default', function (): void {
    $this->app->instance(FacilitatorClient::class, new StubFacilitator());

    Route::middleware((string) RequirePayment::using('0.01', 'UNKNOWN'))
        ->get('/unknown', fn () => 'ok');

    expect(fn () => $this->withoutExceptionHandling()->get('/unknown'))
        ->toThrow(RuntimeException::class, 'Unknown x402 asset symbol "UNKNOWN"');
});

it('falls back to the default asset block when the configured default symbol is requested', function (): void {
    $this->app->instance(FacilitatorClient::class, new StubFacilitator());

    // Default symbol is USDC (config/x402.php), but the assets map only lists USDC under
    // a different decimals/eip712 set. Configure a default with a non-overlapping symbol
    // and request it explicitly — the fallback should fire.
    config()->set('x402.asset', [
        'address' => '0xdefault',
        'symbol' => 'DEFAULTCOIN',
        'decimals' => 6,
        'eip712' => ['name' => 'Default', 'version' => '1'],
    ]);

    Route::middleware((string) RequirePayment::using('0.01', 'DEFAULTCOIN'))
        ->get('/default', fn () => 'ok');

    $response = $this->get('/default');
    $body = challengeOf($response);
    expect($body['accepts'][0]['asset'])->toBe('0xdefault');
});

it('dispatches OutboundPaymentSent when Http::withX402 retries with a signed payment', function (): void {
    Event::fake([OutboundPaymentSent::class]);

    Http::fake([
        'api.example.com/data' => Http::sequence()
            ->push([
                'x402Version' => 1,
                'error' => 'Payment required.',
                'accepts' => [[
                    'scheme' => 'exact',
                    'network' => 'eip155:8453',
                    'maxAmountRequired' => '10000',
                    'asset' => '0x833589fcd6edb6e08f4c7c32d4f71b54bda02913',
                    'payTo' => '0x000000000000000000000000000000000000beef',
                    'maxTimeoutSeconds' => 60,
                    'extra' => ['name' => 'USD Coin', 'version' => '2'],
                ]],
            ], 402)
            ->push(['ok' => true], 200),
    ]);

    Http::withX402()->get('https://api.example.com/data');

    Event::assertDispatched(
        OutboundPaymentSent::class,
        fn (OutboundPaymentSent $e): bool => $e->amount === '10000' && $e->payTo === '0x000000000000000000000000000000000000beef',
    );
});

it('FakeFacilitator wired via X402::fake records calls', function (): void {
    Route::middleware((string) RequirePayment::using('0.01'))
        ->get('/fake', fn () => 'ok');

    $fake = X402::fake();

    $this->withHeader('PAYMENT-SIGNATURE', paymentHeader())->get('/fake');

    expect($fake->verifyCalls())->toHaveCount(1)
        ->and($fake->settleCalls())
        ->toHaveCount(1);
});
