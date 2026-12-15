<?php

declare(strict_types=1);

namespace X402\Laravel\Client;

use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use X402\Client\ChallengeSigner;
use X402\Client\PrivateKeyWallet;
use X402\Client\Wallet;
use X402\Exceptions\NoPayableOfferException;
use X402\Laravel\Events\OutboundPaymentSent;
use X402\Protocol\Version;

/**
 * Registers the `Http::withX402()` macro on Laravel's HTTP client factory.
 *
 * Implementation: a Guzzle handler-stack middleware that catches 402, lets
 * php-x402's ChallengeSigner pay an offer, and
 * retries with the payment header. Plugs into Guzzle's promise pipeline
 * directly so it composes with retry, logging, and macro chains the host
 * already uses.
 */
final class HttpClientMacro
{
    public static function register(HttpFactory $http, Container $container): void
    {
        $factory = static function (?string $privateKey = null, mixed $context = null) use ($container): callable {
            $wallet = $privateKey !== null
                ? new PrivateKeyWallet($privateKey)
                : $container->make(WalletResolver::class)->resolve($context);

            $events = $container->make(Dispatcher::class);

            // `x402.version` is the version this app serves, not the one the
            // upstream speaks. A 402 without a PAYMENT-REQUIRED header comes
            // from a v1 server, so that is the only fallback that can work.
            return self::guzzleMiddleware($wallet, Version::V1, $events, $context);
        };

        $http::macro('withX402', function (?string $privateKey = null, mixed $context = null) use ($factory): PendingRequest {
            /** @var PendingRequest $self */
            $self = $this; // @phpstan-ignore-line — macro $this binding

            return $self->withMiddleware($factory($privateKey, $context));
        });
    }

    /**
     * Build the Guzzle handler-stack middleware closure.
     *
     * The returned middleware throws {@see NoPayableOfferException} when the
     * server has no offer that it can pay. Nothing is signed or sent then.
     *
     * @param  Version  $version  Used when the 402 has no PAYMENT-REQUIRED header. With that header, the server speaks v2.
     */
    public static function guzzleMiddleware(Wallet $wallet, Version $version, Dispatcher $events, mixed $context = null): Closure
    {
        $signer = new ChallengeSigner($wallet, version: $version);

        return static fn (callable $next): Closure => static function (RequestInterface $request, array $options) use ($next, $signer, $events, $context) {
            /** @var PromiseInterface $promise */
            $promise = $next($request, $options);

            return $promise->then(static function (ResponseInterface $response) use ($next, $request, $options, $signer, $events, $context) {
                if ($response->getStatusCode() !== 402) {
                    return $response;
                }

                $signed = $signer->answer($request, $response);

                $events->dispatch(new OutboundPaymentSent(
                    url: (string) $request->getUri(),
                    amount: $signed->challenge->amount,
                    asset: $signed->challenge->asset,
                    network: $signed->challenge->network,
                    payTo: $signed->challenge->payTo,
                    context: $context,
                ));

                return $next($signed->request, $options);
            });
        };
    }
}
