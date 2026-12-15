<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use X402\Client\PrivateKeyWallet;
use X402\Client\SpendingLimits;
use X402\Exceptions\NoPayableOfferException;
use X402\Laravel\Events\OutboundPaymentSent;
use X402\Laravel\Tests\Stubs\TokenAddress;
use X402\Protocol\PaymentRequired;
use X402\Schemes\Evm\Eip712Hasher;
use X402\Schemes\Evm\SignatureVerifier;

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function v2Offer(array $overrides = []): array
{
    return [
        'scheme' => 'exact',
        'network' => 'eip155:84532',
        'amount' => '10000',
        'asset' => TokenAddress::BASE_SEPOLIA_USDC,
        'payTo' => '0x000000000000000000000000000000000000beef',
        'maxTimeoutSeconds' => 60,
        'extra' => ['name' => 'USDC', 'version' => '2'],
        ...$overrides,
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function v1Offer(array $overrides = []): array
{
    $offer = v2Offer(['network' => 'base-sepolia', 'maxAmountRequired' => '10000', ...$overrides]);
    unset($offer['amount']);

    return $offer;
}

/**
 * Pay a server that sends one offer, and return the paid request.
 *
 * @param  array<string, mixed>  $offer
 */
function payOffer(array $offer, int $serverVersion): Request
{
    $challenge = ['x402Version' => $serverVersion, 'error' => 'Payment required.', 'accepts' => [$offer]];

    Http::fake(['api.example.com/*' => Http::sequence()
        ->push(
            $serverVersion === 1 ? $challenge : '',
            402,
            $serverVersion === 1 ? [] : ['PAYMENT-REQUIRED' => base64_encode(json_encode($challenge, JSON_THROW_ON_ERROR))],
        )
        ->push(['ok' => true]),
    ]);

    expect(Http::withX402()->get('https://api.example.com/data')->status())->toBe(200);

    $paid = Http::recorded()->last() ?? throw new LogicException('No request was sent.');

    return $paid[0];
}

/**
 * @return array{x402Version: int, scheme: string, network: string, accepted?: array<string, mixed>, payload: array{signature: string, authorization: array{from: string, to: string, value: string, validAfter: int|string, validBefore: int|string, nonce: string}}}
 */
function paymentEnvelope(Request $request, string $header): array
{
    /** @var array{x402Version: int, scheme: string, network: string, accepted?: array<string, mixed>, payload: array{signature: string, authorization: array{from: string, to: string, value: string, validAfter: int|string, validBefore: int|string, nonce: string}}} */
    return json_decode((string) base64_decode($request->toPsrRequest()->getHeaderLine($header), true), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * Recover who signed the authorization on the wire, under the given domain.
 *
 * @param  array{signature: string, authorization: array{from: string, to: string, value: string, validAfter: int|string, validBefore: int|string, nonce: string}}  $payload
 */
function recoverSigner(array $payload, string $domainName, int $chainId, string $asset = TokenAddress::BASE_SEPOLIA_USDC): string
{
    $digest = new Eip712Hasher()->digest(
        ['name' => $domainName, 'version' => '2', 'chainId' => $chainId, 'verifyingContract' => $asset],
        $payload['authorization'],
    );

    return strtolower(new SignatureVerifier()->recover($digest, $payload['signature']));
}

function configuredWalletAddress(): string
{
    return strtolower(new PrivateKeyWallet('0x' . str_repeat('1', 64))->address());
}

it('sends validAfter and validBefore as decimal strings', function (int $serverVersion, string $header): void {
    $offer = $serverVersion === 1 ? v1Offer() : v2Offer();
    $authorization = paymentEnvelope(payOffer($offer, $serverVersion), $header)['payload']['authorization'];

    expect($authorization['validAfter'])->toBeString()->toMatch('/^\d+$/')
        ->and($authorization['validBefore'])->toBeString()->toMatch('/^\d+$/');
})->with([
    'v1' => [1, 'X-PAYMENT'],
    'v2' => [2, 'PAYMENT-SIGNATURE'],
]);

it('echoes the chosen offer in accepted to a v2 server', function (): void {
    $envelope = paymentEnvelope(payOffer(v2Offer(), 2), 'PAYMENT-SIGNATURE');

    // Reference servers match `accepted` against their own offer, field by field.
    expect($envelope['x402Version'])->toBe(2)
        ->and($envelope['accepted'] ?? null)->toEqual(v2Offer())
        ->and(recoverSigner($envelope['payload'], 'USDC', 84532))->toBe(configuredWalletAddress());
});

it('signs with the chain id of a v1 network name', function (): void {
    $envelope = paymentEnvelope(payOffer(v1Offer(), 1), 'X-PAYMENT');

    expect($envelope['network'])->toBe('base-sepolia')
        ->and($envelope)->not->toHaveKey('accepted')
        ->and(recoverSigner($envelope['payload'], 'USDC', 84532))->toBe(configuredWalletAddress());
});

it('signs with the known USDC domain when the offer has no extra', function (string $network, string $asset, string $domainName, int $chainId): void {
    $offer = v2Offer(['network' => $network, 'asset' => $asset]);
    unset($offer['extra']);

    $envelope = paymentEnvelope(payOffer($offer, 2), 'PAYMENT-SIGNATURE');

    expect(recoverSigner($envelope['payload'], $domainName, $chainId, $asset))->toBe(configuredWalletAddress());
})->with([
    'Base Sepolia' => ['eip155:84532', TokenAddress::BASE_SEPOLIA_USDC, 'USDC', 84532],
    'Base mainnet' => ['eip155:8453', '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913', 'USD Coin', 8453],
]);

it('refuses to sign when the EIP-712 domain is unknown', function (): void {
    $offer = v2Offer(['network' => 'eip155:7777777']);
    unset($offer['extra']);

    payOffer($offer, 2);
})->throws(NoPayableOfferException::class, 'Offer on eip155:7777777: EIP-712 domain unresolved');

it('pays a v1 server in v1 whatever x402.version says', function (string $configured): void {
    config()->set('x402.version', $configured);

    $request = payOffer(v1Offer(), 1);

    expect($request->hasHeader('PAYMENT-SIGNATURE'))->toBeFalse()
        ->and(paymentEnvelope($request, 'X-PAYMENT')['x402Version'])->toBe(1);
})->with(['v1', 'v2']);

it('pays $1 on the shipped config', function (): void {
    $envelope = paymentEnvelope(payOffer(v2Offer(['amount' => '1000000']), 2), 'PAYMENT-SIGNATURE');

    expect($envelope['payload']['authorization']['value'])->toBe('1000000');
});

it('sends no payment above the configured maximum', function (array $config, string $amount, string $maximum): void {
    config()->set($config);
    Event::fake([OutboundPaymentSent::class]);

    expect(fn (): Request => payOffer(v2Offer(['amount' => $amount]), 2))
        ->toThrow(NoPayableOfferException::class, 'above the maximum of ' . $maximum);

    Http::assertSentCount(1);
    Event::assertNotDispatched(OutboundPaymentSent::class);
})->with([
    'shipped config' => [[], '1000001', '1000000'],
    'own maximum' => [['x402.spending_limits.max_usd' => '0.005'], '10000', '5000'],
]);

it('reports the offer it paid when it skips one', function (): void {
    Event::fake([OutboundPaymentSent::class]);
    $offers = [v2Offer(['amount' => '5000000']), v2Offer(['amount' => '20000'])];
    Http::fakeSequence()
        ->push('', 402, ['PAYMENT-REQUIRED' => base64_encode(json_encode(['x402Version' => 2, 'accepts' => $offers], JSON_THROW_ON_ERROR))])
        ->push('ok');

    Http::withX402()->get('https://api.example.com/data');

    Event::assertDispatched(OutboundPaymentSent::class, fn (OutboundPaymentSent $event): bool => $event->amount === '20000');
});

it('pays once per call when the server redirects after a payment', function (): void {
    $challenge = ['PAYMENT-REQUIRED' => base64_encode(json_encode(['x402Version' => 2, 'accepts' => [v2Offer()]], JSON_THROW_ON_ERROR))];
    Http::fake(fn (Request $request) => $request->hasHeader('PAYMENT-SIGNATURE')
        ? Http::response('', 307, ['Location' => 'https://api.example.com/again'])
        : Http::response('', 402, $challenge));
    Event::fake([OutboundPaymentSent::class]);
    $client = Http::withX402();

    expect($client->get('https://api.example.com/data')->status())->toBe(402);
    Event::assertDispatchedTimes(OutboundPaymentSent::class, 1);

    $client->get('https://api.example.com/data');
    Event::assertDispatchedTimes(OutboundPaymentSent::class, 2);
});

it('pays after a redirect to the paid page', function (): void {
    Http::fakeSequence()
        ->push('', 301, ['Location' => 'https://api.example.com/data/'])
        ->push('', 402, ['PAYMENT-REQUIRED' => base64_encode(json_encode(['x402Version' => 2, 'accepts' => [v2Offer()]], JSON_THROW_ON_ERROR))])
        ->push('ok');

    expect(Http::withX402()->get('https://api.example.com/data')->body())->toBe('ok');
});

it('reads the spending limits from config', function (array $config, string $amount, string $asset, bool $mayPay): void {
    config()->set('x402.spending_limits', $config);

    $refusal = resolve(SpendingLimits::class)->refusal(new PaymentRequired(
        scheme: 'exact',
        network: 'eip155:84532',
        amount: $amount,
        asset: $asset,
        payTo: '0x000000000000000000000000000000000000beef',
    ));

    expect($refusal === null)->toBe($mayPay);
})->with([
    'keeps the $1 maximum when max_usd is missing' => [[], '1000001', TokenAddress::BASE_SEPOLIA_USDC, false],
    'max_usd raises the maximum' => [['max_usd' => '5'], '5000000', TokenAddress::BASE_SEPOLIA_USDC, true],
    'max_usd may be a number' => [['max_usd' => 0.25], '250001', TokenAddress::BASE_SEPOLIA_USDC, false],
    'max_usd null removes the maximum' => [['max_usd' => null], '99000000', TokenAddress::BASE_SEPOLIA_USDC, true],
    'networks allows a listed network' => [['networks' => ['base-sepolia']], '10000', TokenAddress::BASE_SEPOLIA_USDC, true],
    'networks refuses any other network' => [['networks' => ['base']], '10000', TokenAddress::BASE_SEPOLIA_USDC, false],
    'networks may be a single name' => [['networks' => 'base'], '10000', TokenAddress::BASE_SEPOLIA_USDC, false],
    'an unlisted token is refused' => [[], '10000', TokenAddress::NOT_USDC, false],
    'tokens allows a token up to its maximum' => [['tokens' => ['base-sepolia' => [TokenAddress::NOT_USDC => 10000]]], '10000', TokenAddress::NOT_USDC, true],
    'tokens refuses more than that maximum' => [['tokens' => ['base-sepolia' => [TokenAddress::NOT_USDC => '9999']]], '10000', TokenAddress::NOT_USDC, false],
    'any_token allows every token' => [['any_token' => true], '10000', TokenAddress::NOT_USDC, true],
]);

it('refuses a max_usd that is not an amount', function (): void {
    config()->set('x402.spending_limits.max_usd', '');

    Http::withX402();
})->throws(InvalidArgumentException::class);
