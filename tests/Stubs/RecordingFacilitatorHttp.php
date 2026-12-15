<?php

declare(strict_types=1);

namespace X402\Laravel\Tests\Stubs;

use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Stands in for the facilitator's HTTP API: accepts every payment and keeps
 * the decoded request bodies, so a test can assert what goes on that wire.
 * Set `$settleAnswers` to answer the next /settle calls differently.
 */
final class RecordingFacilitatorHttp implements ClientInterface
{
    /** @var list<array{path: string, body: array{x402Version: int, paymentPayload: array{x402Version: int, network: string, accepted?: array<string, mixed>}, paymentRequirements: array<string, mixed>}}> */
    public array $calls = [];

    /** @var list<ResponseInterface> */
    public array $settleAnswers = [];

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        /** @var array{x402Version: int, paymentPayload: array{x402Version: int, network: string, accepted?: array<string, mixed>}, paymentRequirements: array<string, mixed>} $body */
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

        $path = basename($request->getUri()->getPath());
        $this->calls[] = ['path' => $path, 'body' => $body];

        $answer = $path === 'settle' ? array_shift($this->settleAnswers) : null;

        return $answer ?? new Response(200, [], '{"isValid":true,"success":true,"transaction":"0xtx","network":"eip155:84532","payer":"0xpayer"}');
    }
}
