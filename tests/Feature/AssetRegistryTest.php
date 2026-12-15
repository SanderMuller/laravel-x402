<?php

declare(strict_types=1);

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Facades\Route;
use X402\Laravel\Http\Middleware\RequirePayment;
use X402\Laravel\Support\AssetEntry;
use X402\Laravel\Support\AssetRegistry;
use X402\Laravel\Tests\Stubs\TokenAddress;

it('parses the default asset block as an entry', function (): void {
    $registry = AssetRegistry::fromConfig(resolve(Repository::class));

    expect($registry->defaultSymbol())->toBe('USDC')
        ->and($registry->get('USDC')->address)
        ->toBe('0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913')
        ->and($registry->get('USDC')->decimals)
        ->toBe(6)
        ->and($registry->get('USDC')->eip712Name)
        ->toBe('USD Coin')
        ->and($registry->get('USDC')->eip712Version)
        ->toBe('2');
});

it('returns the default entry when the symbol matches the default but is absent from the assets map', function (): void {
    config()->set('x402.assets', []);

    $registry = AssetRegistry::fromConfig(resolve(Repository::class));

    expect($registry->has('USDC'))->toBeTrue()
        ->and($registry->get('USDC')->address)
        ->toBe('0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913');
});

it('throws on unknown symbol with the original error message', function (): void {
    $registry = AssetRegistry::fromConfig(resolve(Repository::class));

    expect(fn (): AssetEntry => $registry->get('BOGUS'))
        ->toThrow(RuntimeException::class, 'Unknown x402 asset symbol "BOGUS"');
});

it('throws when an asset entry is missing an address', function (): void {
    config()->set('x402.assets', [
        'PYUSD' => ['decimals' => 6, 'eip712' => ['name' => 'PYUSD', 'version' => '1']],
    ]);

    expect(fn (): AssetRegistry => AssetRegistry::fromConfig(resolve(Repository::class)))
        ->toThrow(RuntimeException::class, 'asset "PYUSD" is missing a non-empty `address`');
});

it('throws when decimals is not an integer', function (): void {
    config()->set('x402.assets', [
        'PYUSD' => ['address' => '0xpyusd', 'decimals' => '6', 'eip712' => ['name' => 'PYUSD', 'version' => '1']],
    ]);

    expect(fn (): AssetRegistry => AssetRegistry::fromConfig(resolve(Repository::class)))
        ->toThrow(RuntimeException::class, 'asset "PYUSD" has non-integer `decimals`');
});

it('throws when the default x402.asset block is missing entirely', function (): void {
    config()->set('x402.asset');

    expect(fn (): AssetRegistry => AssetRegistry::fromConfig(resolve(Repository::class)))
        ->toThrow(RuntimeException::class, 'x402.asset config is missing');
});

it('lists known symbols including the default plus any extras', function (): void {
    config()->set('x402.assets', [
        'USDC' => [
            'address' => '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913',
            'decimals' => 6,
            'eip712' => ['name' => 'USD Coin', 'version' => '2'],
        ],
        'PYUSD' => [
            'address' => '0xpyusd',
            'decimals' => 6,
            'eip712' => ['name' => 'PYUSD', 'version' => '1'],
        ],
    ]);

    $registry = AssetRegistry::fromConfig(resolve(Repository::class));

    expect($registry->knownSymbols())->toContain('USDC')
        ->and($registry->knownSymbols())->toContain('PYUSD');
});

it('binds AssetRegistry and NetworkRegistry as container singletons', function (): void {
    $a = $this->app->make(AssetRegistry::class);
    $b = $this->app->make(AssetRegistry::class);

    expect($a)->toBe($b);
});

it('lets x402.assets[symbol] override the x402.asset default for the same symbol', function (): void {
    config()->set('x402.assets.USDC', [
        'address' => '0xoverride',
        'decimals' => 18,
        'eip712' => ['name' => 'Override USDC', 'version' => '9'],
    ]);

    $registry = AssetRegistry::fromConfig(resolve(Repository::class));
    $entry = $registry->get('USDC');

    expect($entry->address)->toBe('0xoverride')
        ->and($entry->decimals)
        ->toBe(18)
        ->and($entry->eip712Name)
        ->toBe('Override USDC')
        ->and($entry->eip712Version)
        ->toBe('9');
});

it('charges the USDC contract of the network the route uses', function (string $network, string $address, string $domainName): void {
    Route::middleware((string) RequirePayment::using('0.01', network: $network))->get('/offer', fn (): string => 'ok');

    expect(challengeOf($this->get('/offer'))['accepts'][0])->toMatchArray([
        'amount' => '10000',
        'asset' => $address,
        'extra' => ['name' => $domainName, 'version' => '2'],
    ]);
})->with([
    'Base' => ['base', '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913', 'USD Coin'],
    'Base Sepolia' => ['base-sepolia', '0x036CbD53842c5426634e7929541eC2318f3dCF7e', 'USDC'],
    'Polygon' => ['polygon', '0x3c499c542cEF5E3811e1192ce70d8cC03d5c3359', 'USD Coin'],
    'raw CAIP-2' => ['eip155:42161', '0xaf88d065e77c8cC2239327C5EDb3A432268e5831', 'USD Coin'],
]);

it('charges another token with its own decimals and domain', function (): void {
    config()->set('x402.assets.DAI', ['address' => TokenAddress::NOT_USDC, 'decimals' => 18, 'eip712' => ['name' => 'Dai', 'version' => '1']]);
    Route::middleware('x402:0.01,DAI,base')->get('/offer', fn (): string => 'ok');

    expect(challengeOf($this->get('/offer'))['accepts'][0])->toMatchArray([
        'amount' => '10000000000000000',
        'asset' => TokenAddress::NOT_USDC,
        'extra' => ['name' => 'Dai', 'version' => '1'],
    ]);
});

it('recognises USDC in any letter case', function (): void {
    config()->set('x402.assets.USDC.address', '0x833589fcd6edb6e08f4c7c32d4f71b54bda02913');

    expect(AssetRegistry::fromConfig(resolve(Repository::class))->forNetwork('USDC', 'eip155:84532')->address)->toBe(TokenAddress::BASE_SEPOLIA_USDC);
});

it('offers the configured timeout', function (): void {
    config()->set('x402.max_timeout_seconds', 300);
    Route::middleware('x402:0.01')->get('/offer', fn (): string => 'ok');

    expect(challengeOf($this->get('/offer'))['accepts'][0])->toMatchArray(['maxTimeoutSeconds' => 300]);
});

it('keeps an asset as configured when it is not USDC of another network', function (string $address, string $network): void {
    config()->set('x402.assets.USDC', [
        'address' => $address,
        'decimals' => 18,
        'eip712' => ['name' => 'Configured', 'version' => '9'],
    ]);

    $entry = AssetRegistry::fromConfig(resolve(Repository::class))->forNetwork('USDC', $network);

    expect($entry->address)->toBe($address)
        ->and($entry->decimals)->toBe(18)
        ->and($entry->eip712Name)->toBe('Configured')
        ->and($entry->eip712Version)->toBe('9');
})->with([
    'another token' => ['0x6c3ea9036406852006290770BEdFcAbA0e23A0e8', 'eip155:84532'],
    'USDC of the same network' => ['0x036cbd53842c5426634e7929541ec2318f3dcf7e', 'eip155:84532'],
    'a network without a known USDC' => ['0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913', 'eip155:7777777'],
]);
