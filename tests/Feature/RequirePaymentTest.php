<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use X402\Facilitator\FacilitatorClient;
use X402\Laravel\Tests\Stubs\StubFacilitator;

beforeEach(function (): void {
    Route::middleware('x402:0.01,USDC,base')->get('/premium', fn () => 'paid content');
});

it('returns 402 with a v2 challenge when no signature is sent', function (): void {
    $response = $this->get('/premium');

    expect($response->getStatusCode())->toBe(402)
        ->and(challengeOf($response))->toMatchArray(['x402Version' => 2, 'error' => 'Payment required.']);
});

it('passes through after a successful settlement', function (): void {
    $this->app->instance(FacilitatorClient::class, new StubFacilitator());

    $response = $this->withHeader('PAYMENT-SIGNATURE', paymentHeader())->get('/premium');

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getContent())
        ->toBe('paid content')
        ->and($response->headers->get('PAYMENT-RESPONSE'))->not->toBeNull();
});
