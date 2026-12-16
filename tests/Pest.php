<?php

declare(strict_types=1);

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Date;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use X402\Facilitator\FacilitatorClient;
use X402\Laravel\Facilitator\DispatchingFacilitator;
use X402\Laravel\Facilitator\DispatchingFacilitatorFactory;
use X402\Laravel\Support\PaymentContextRegistry;
use X402\Laravel\Tests\TestCase;

pest()
    ->extend(TestCase::class)
    ->in('Feature');
uses()->in('Arch');

pest()->tia()->locally();

function wrapForFacilitatorTest(FacilitatorClient $inner): DispatchingFacilitator
{
    return DispatchingFacilitatorFactory::wrap(
        inner: $inner,
        events: resolve(Dispatcher::class),
        context: resolve(PaymentContextRegistry::class),
        container: app(),
    );
}

/**
 * A v2 `PAYMENT-SIGNATURE` value for 0.01 USDC on Base mainnet, the offer
 * that `RequirePayment::using('0.01')` makes on the shipped config. It has a
 * retry token, as a client gets it from the challenge.
 *
 * @param  array<string, string>  $authorization  Overrides for the signed fields.
 */
function paymentHeader(string $signature = '0xdeadbeef', array $authorization = []): string
{
    return base64_encode(json_encode([
        'x402Version' => 2,
        'accepted' => [
            'scheme' => 'exact',
            'network' => 'eip155:8453',
            'amount' => '10000',
            'asset' => '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913',
            'payTo' => config('x402.recipient'),
            'maxTimeoutSeconds' => 60,
            'extra' => ['name' => 'USD Coin', 'version' => '2'],
        ],
        'payload' => [
            'signature' => $signature,
            'authorization' => [
                'from' => '0xpayer',
                'to' => config('x402.recipient'),
                'value' => '10000',
                'validAfter' => (string) (Date::now()->getTimestamp() - 10),
                'validBefore' => (string) (Date::now()->getTimestamp() + 60),
                'nonce' => '0x' . bin2hex(random_bytes(32)),
                ...$authorization,
            ],
        ],
        'extensions' => ['php-x402-retry-token' => ['info' => ['token' => bin2hex(random_bytes(16))]]],
    ], JSON_THROW_ON_ERROR));
}

/**
 * Decode the v2 challenge of a 402 (or 400) response.
 *
 * @param  TestResponse<Response>  $response
 * @return array{x402Version: int, error: string, resource: array{url: string, description?: string}, accepts: non-empty-list<array{scheme: string, network: string, amount: string, asset: string, payTo: string}>, extensions: array<string, mixed>}
 */
function challengeOf(TestResponse $response): array
{
    /** @var array{x402Version: int, error: string, resource: array{url: string, description?: string}, accepts: non-empty-list<array{scheme: string, network: string, amount: string, asset: string, payTo: string}>, extensions: array<string, mixed>} */
    return json_decode((string) base64_decode((string) $response->headers->get('PAYMENT-REQUIRED'), true), true, flags: JSON_THROW_ON_ERROR);
}
