<?php

declare(strict_types=1);

namespace X402\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Bridges a PSR-15 inner handler back to a Laravel `Closure $next`. Used by
 * both {@see RequirePayment} and {@see CachePaymentResponse} after their
 * upstream PSR-15 component (`PaymentEnforcer` / `PaymentResponseCache`)
 * delegates to the next layer.
 *
 * Side-effect: if the upstream attaches an `x402.verify` attribute on the
 * PSR request, it is forwarded onto the Laravel request as `x402_verify` so
 * controllers can see who pays via the `x402Verify()` Request macro. Only
 * `PaymentEnforcer` attaches it, so the forward is a no-op behind
 * `PaymentResponseCache` — safe to share between the two middlewares.
 *
 * @internal
 */
final class PsrInnerHandler implements RequestHandlerInterface
{
    public private(set) ?Response $page = null;

    /** The body of a page that answered with a file or a stream. */
    private ?StreamInterface $streamedBody = null;

    public function __construct(
        private readonly Closure $next,
        private readonly Request $original,
        private readonly PsrHttpFactory $symfonyToPsr,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $verify = $request->getAttribute('x402.verify');

        if ($verify !== null) {
            $this->original->attributes->set('x402_verify', $verify);
        }

        /** @var Response $symfonyResponse */
        $symfonyResponse = ($this->next)($this->original);
        $this->page = $symfonyResponse;

        $response = $this->symfonyToPsr->createResponse($symfonyResponse);

        if ($symfonyResponse instanceof BinaryFileResponse || $symfonyResponse instanceof StreamedResponse) {
            $this->streamedBody = $response->getBody();
        }

        return $response;
    }

    /**
     * Convert the answer of the upstream component back for Laravel.
     *
     * A file or a stream stays a stream. The buyer is charged at this point,
     * and a body that does not fit in memory would cost them the content.
     */
    public function toSymfony(ResponseInterface $response, HttpFoundationFactory $psrToSymfony): Response
    {
        return $psrToSymfony->createResponse($response, streamed: $response->getBody() === $this->streamedBody);
    }
}
