<?php

declare(strict_types=1);

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;
use X402\Laravel\Facades\X402;

/**
 * Send a request as a web server passes it on. `$this->get()` cleans the path
 * first, so it cannot send `/premium/` or `/index.php/premium`.
 *
 * @param  array<string, string>  $server
 */
function requestFromWebServer(string $uri, string $scriptName = '/index.php', array $server = []): Response
{
    return resolve(Kernel::class)->handle(new Request(server: [
        'HTTP_HOST' => 'localhost',
        'HTTP_USER_AGENT' => 'GPTBot/1.0',
        'REQUEST_METHOD' => 'GET',
        'REQUEST_URI' => $uri,
        'SCRIPT_NAME' => $scriptName,
        'SCRIPT_FILENAME' => '/var/www/public' . $scriptName,
        ...$server,
    ]));
}

beforeEach(function (): void {
    Route::get('/premium', fn (): string => 'paid content')->middleware('x402:0.01');
    Route::get('/bots/{page}', fn (): string => 'paid content')->middleware('x402.bots:0.01');
    Route::get('/', fn (): string => 'paid content')->middleware('x402:0.01');
    Route::get('/cached', fn (): string => 'paid content')->middleware(['x402.cache', 'x402:0.01']);
});

it('asks for payment however the client writes the path', function (string $uri): void {
    $response = requestFromWebServer($uri);

    expect($response->getStatusCode())->toBe(402)
        ->and($response->getContent())->not->toContain('paid content');
})->with([
    '/premium', '/premium/', '/premium//', '/premium/?a=b', '/%70remium', '/index.php/premium', '/index.php/premium/',
    '/', '/index.php', '/index.php/',
    '/bots/a/', '/index.php/bots/a', '/bots/a b', '/bots/é', '/bots/%C3%A9', '/bots/[a]',
    '/cached/', '/index.php/cached',
]);

it('asks for payment when the app runs in a subfolder', function (): void {
    expect(requestFromWebServer('/shop/premium', scriptName: '/shop/index.php')->getStatusCode())->toBe(402)
        ->and(requestFromWebServer('/shop/index.php/premium', scriptName: '/shop/index.php')->getStatusCode())->toBe(402);
});

it('asks for payment when a proxy adds a path prefix', function (): void {
    TrustProxies::at('10.0.0.1');

    $response = requestFromWebServer('/premium', server: ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_PREFIX' => '/shop']);

    expect($response->getStatusCode())->toBe(402);
});

it('serves the page to a buyer who pays on another spelling', function (string $uri): void {
    $facilitator = X402::fake();
    $payment = base64_encode((string) json_encode([
        'scheme' => 'exact',
        'network' => 'eip155:8453',
        'payload' => [
            'signature' => '0xdeadbeef',
            'authorization' => [
                'from' => '0xfrom',
                'to' => config('x402.recipient'),
                'value' => '10000',
                'validAfter' => Date::now()->getTimestamp() - 10,
                'validBefore' => Date::now()->getTimestamp() + 60,
                'nonce' => '0x' . bin2hex(random_bytes(32)),
            ],
        ],
    ]));

    $response = requestFromWebServer($uri, server: ['HTTP_X_PAYMENT' => $payment]);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getContent())->toBe('paid content')
        ->and($facilitator->settleCalls())->toHaveCount(1);
})->with(['/premium/', '/cached/']);
