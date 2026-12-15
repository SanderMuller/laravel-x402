<?php

declare(strict_types=1);

namespace X402\Laravel\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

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
final readonly class PsrInnerHandler implements RequestHandlerInterface
{
    public function __construct(
        private Closure $next,
        private Request $original,
        private PsrHttpFactory $symfonyToPsr,
    ) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $verify = $request->getAttribute('x402.verify');

        if ($verify !== null) {
            $this->original->attributes->set('x402_verify', $verify);
        }

        /** @var Response $symfonyResponse */
        $symfonyResponse = ($this->next)($this->original);

        return $this->symfonyToPsr->createResponse($symfonyResponse);
    }
}
