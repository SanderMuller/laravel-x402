<?php

declare(strict_types=1);

use GuzzleHttp\Client;
use Psr\Http\Client\ClientInterface;
use X402\Exceptions\FacilitatorException;
use X402\Facilitator\FacilitatorClient;
use X402\Laravel\Client\GuzzlePsrClient;

it('gives up on a facilitator that takes the request and never answers', function (): void {
    $silent = stream_socket_server('tcp://127.0.0.1:0');
    assert($silent !== false);

    config()->set('x402.facilitator.url', 'http://' . stream_socket_get_name($silent, remote: false));
    config()->set('x402.facilitator.timeout', 1);

    resolve(FacilitatorClient::class)->supported();
})->throws(FacilitatorException::class, 'timed out');

it('waits 90 seconds when the published config has no timeout yet', function (): void {
    config()->set('x402.facilitator', ['url' => 'https://facilitator.test', 'auth' => []]);

    $guzzle = new ReflectionProperty(GuzzlePsrClient::class, 'client')->getValue(resolve(ClientInterface::class));

    expect($guzzle)->toBeInstanceOf(Client::class)
        ->and($guzzle->getConfig('timeout'))->toBe(90);
});
