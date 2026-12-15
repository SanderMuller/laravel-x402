<?php

declare(strict_types=1);

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Psr\Http\Client\ClientInterface;
use X402\Laravel\Http\Middleware\RequirePayment;
use X402\Laravel\Tests\Stubs\RecordingFacilitatorHttp;

/**
 * A route on Base Sepolia, reachable through `Http::withX402()`. Only the
 * facilitator's HTTP API is a stub: client, middleware, response cache and
 * facilitator client are the ones the service provider wires.
 */
beforeEach(function (): void {
    $this->facilitatorHttp = new RecordingFacilitatorHttp();
    $this->app->instance(ClientInterface::class, $this->facilitatorHttp);

    Route::middleware(['x402.cache', (string) RequirePayment::using('0.01', network: 'base-sepolia')])
        ->get('/paid', fn (): array => ['run' => bin2hex(random_bytes(8))]);

    Http::fake(function (Request $request): PromiseInterface {
        $response = $this->get($request->url(), array_map(static fn (array $values): string => implode(', ', $values), $request->toPsrRequest()->getHeaders()));

        return Http::response((string) $response->getContent(), $response->getStatusCode(), $response->headers->all());
    });
});

it('serves, settles and replays one payment on protocol v2 by default', function (): void {
    $challenge = $this->get('/paid');

    expect($challenge->getStatusCode())->toBe(402)
        ->and($challenge->headers->has('PAYMENT-REQUIRED'))->toBeTrue()
        ->and($challenge->getContent())->toBe('');

    $paid = Http::withX402()->get('http://localhost/paid');

    expect($paid->status())->toBe(200)
        ->and($paid->header('PAYMENT-RESPONSE'))->not->toBe('')
        ->and(array_column($this->facilitatorHttp->calls, 'path'))->toBe(['verify', 'settle']);

    foreach ($this->facilitatorHttp->calls as $call) {
        expect($call['body']['x402Version'])->toBe(2)
            ->and($call['body']['paymentPayload']['x402Version'])->toBe(2)
            ->and($call['body']['paymentPayload']['accepted'] ?? null)->toBe($call['body']['paymentRequirements'])
            ->and($call['body']['paymentRequirements']['network'])->toBe('eip155:84532')
            ->and($call['body']['paymentRequirements']['asset'])->toBe('0x036CbD53842c5426634e7929541eC2318f3dCF7e')
            ->and($call['body']['paymentRequirements']['extra'])->toBe(['name' => 'USDC', 'version' => '2']);
    }

    // The response cache has to read the same header as the middleware.
    $retry = $this->get('/paid', ['PAYMENT-SIGNATURE' => sentPaymentHeader('PAYMENT-SIGNATURE')]);

    expect($retry->getStatusCode())->toBe(200)
        ->and($retry->getContent())->toBe($paid->body())
        ->and($this->facilitatorHttp->calls)->toHaveCount(2);
});

it('serves, settles and replays one payment on protocol v1 when configured', function (): void {
    config()->set('x402.version', 'v1');
    // v1 names networks by slug. Without a map entry, the slug stays as it is.
    config()->set('x402.networks', []);

    $challenge = $this->get('/paid');

    expect($challenge->getStatusCode())->toBe(402)
        ->and($challenge->headers->has('PAYMENT-REQUIRED'))->toBeFalse()
        ->and($challenge->json('x402Version'))->toBe(1)
        ->and($challenge->json('accepts.0.network'))->toBe('base-sepolia');

    $paid = Http::withX402()->get('http://localhost/paid');

    expect($paid->status())->toBe(200)
        ->and($paid->header('X-PAYMENT-RESPONSE'))->not->toBe('')
        ->and(array_column($this->facilitatorHttp->calls, 'path'))->toBe(['verify', 'settle']);

    foreach ($this->facilitatorHttp->calls as $call) {
        expect($call['body']['x402Version'])->toBe(1)
            ->and($call['body']['paymentPayload']['x402Version'])->toBe(1)
            ->and($call['body']['paymentPayload']['network'])->toBe('base-sepolia')
            ->and($call['body']['paymentPayload'])->not->toHaveKey('accepted')
            ->and($call['body']['paymentRequirements']['network'])->toBe('base-sepolia')
            ->and($call['body']['paymentRequirements']['asset'])->toBe('0x036CbD53842c5426634e7929541eC2318f3dCF7e')
            ->and($call['body']['paymentRequirements']['maxAmountRequired'])->toBe('10000');
    }

    $retry = $this->get('/paid', ['X-PAYMENT' => sentPaymentHeader('X-PAYMENT')]);

    expect($retry->getStatusCode())->toBe(200)
        ->and($retry->getContent())->toBe($paid->body())
        ->and($this->facilitatorHttp->calls)->toHaveCount(2);
});

it('speaks v2 when the config has no version key', function (): void {
    config()->set('x402', Arr::except(config()->array('x402'), 'version'));

    expect($this->get('/paid')->headers->has('PAYMENT-REQUIRED'))->toBeTrue()
        ->and(Http::withX402()->get('http://localhost/paid')->status())->toBe(200)
        ->and($this->facilitatorHttp->calls[0]['body']['x402Version'])->toBe(2);
});

/**
 * The payment header of the last request that `Http::withX402()` sent.
 */
function sentPaymentHeader(string $name): string
{
    $paid = Http::recorded()->last() ?? throw new LogicException('No request was sent.');

    return $paid[0]->toPsrRequest()->getHeaderLine($name);
}
