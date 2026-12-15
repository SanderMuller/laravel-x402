<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use X402\Laravel\Http\Middleware\MiddlewareSpec;
use X402\Laravel\Http\Middleware\RequirePayment;

/**
 * @return list<string>
 */
function listRoutesHeaders(): array
{
    return ['Method', 'URI', 'Kind', 'Amount', 'Asset', 'Network', 'PayTo', 'SkipWhen'];
}

it('reports when no route is guarded', function (): void {
    Route::get('/free', fn (): string => 'ok');

    $this->artisan('x402:list-routes')
        ->expectsOutput('No x402-guarded routes registered.')
        ->assertSuccessful();
});

it('lists a route guarded by the legacy alias triple', function (): void {
    Route::get('/paid', fn (): string => 'ok')->middleware('x402:0.05,EURC,base-sepolia');

    $this->artisan('x402:list-routes')
        ->expectsTable(listRoutesHeaders(), [
            ['GET|HEAD', 'paid', 'RequirePayment', '0.05', 'EURC', 'base-sepolia', '(default)', 'no'],
        ])
        ->assertSuccessful();
});

it('fills in the default asset and the configured network of a short triple', function (): void {
    config()->set('x402.network', 'eip155:84532');
    Route::get('/bots', fn (): string => 'ok')->middleware('x402.bots:0.02');

    $this->artisan('x402:list-routes')
        ->expectsTable(listRoutesHeaders(), [
            ['GET|HEAD', 'bots', 'RequirePaymentFromBots', '0.02', 'USDC', 'eip155:84532', '(default)', 'no'],
        ])
        ->assertSuccessful();
});

it('lists the overrides of a v2 spec token', function (): void {
    $spec = RequirePayment::using('0.01')
        ->payTo('0xroute')
        ->skipWhen(fn (): bool => false);

    Route::post('/spec', fn (): string => 'ok')->middleware((string) $spec);

    $this->artisan('x402:list-routes')
        ->expectsTable(listRoutesHeaders(), [
            ['POST', 'spec', 'RequirePayment', '0.01', 'USDC', 'base', '0xroute', 'yes'],
        ])
        ->assertSuccessful();
});

it('falls back to the triple parse when a spec token does not decode', function (): void {
    $token = MiddlewareSpec::TOKEN_PREFIX . 'corrupt';

    Route::get('/corrupt', fn (): string => 'ok')->middleware(RequirePayment::class . ':' . $token);

    $this->artisan('x402:list-routes')
        ->expectsTable(listRoutesHeaders(), [
            ['GET|HEAD', 'corrupt', 'RequirePayment', $token, 'USDC', 'eip155:8453', '(default)', 'no'],
        ])
        ->assertSuccessful();
});
