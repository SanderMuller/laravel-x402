<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

it('reports the challenge of an unpaid request', function (int $serverVersion): void {
    $challenge = ['x402Version' => $serverVersion, 'error' => 'Payment required.', 'accepts' => [['network' => 'eip155:84532']]];

    Http::fake(['*' => $serverVersion === 1
        ? Http::response($challenge, 402)
        : Http::response('', 402, ['PAYMENT-REQUIRED' => base64_encode(json_encode($challenge, JSON_THROW_ON_ERROR))]),
    ]);

    $arguments = ['url' => 'https://api.example.com/data', '--ping' => true];

    expect(Artisan::call('x402:test-payment', [...$arguments, '--json' => true]))->toBe(0)
        ->and(json_decode(Artisan::output(), true))->toMatchArray(['status' => 402, 'challenge' => $challenge])
        ->and(Artisan::call('x402:test-payment', $arguments))
        ->toBe(0)
        ->and(Artisan::output())
        ->toContain('"error":"Payment required."');
})->with(['v1' => 1, 'v2' => 2]);
