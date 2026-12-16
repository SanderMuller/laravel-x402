<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Protocol version
    |--------------------------------------------------------------------------
    |
    | "v1" or "v2". The version this app serves: the 402 challenge, the
    | facilitator calls and the response cache all use it. Outbound calls
    | through `Http::withX402()` follow the version of the upstream server.
    |
    | Serving v1 needs two more settings, because v1 facilitators refuse
    | CAIP-2 identifiers: `networks` below set to [], and X402_NETWORK set
    | to a slug such as "base".
    */

    'version' => env('X402_VERSION', 'v2'),

    /*
    |--------------------------------------------------------------------------
    | Recipient address
    |--------------------------------------------------------------------------
    |
    | Default EVM address that receives settlements. Per-route overrides
    | possible via the route middleware parameter.
    */

    'recipient' => env('X402_RECIPIENT'),

    /*
    |--------------------------------------------------------------------------
    | Default network (CAIP-2)
    |--------------------------------------------------------------------------
    |
    | Used by the `x402` and `x402.bots` route-string macros when the
    | network parameter is omitted (e.g. `Route::middleware('x402:0.01,USDC')`).
    | Routes that pass an explicit network — `'x402:0.01,USDC,base'` or
    | `RequirePayment::using('0.01', network: 'polygon')` — bypass this
    | default. NetworkRegistry passes raw CAIP-2 values through verbatim.
    |
    | "eip155:8453" = Base mainnet. Other supported: 84532 (Base Sepolia),
    | 1 (Ethereum), 137 (Polygon), 42161 (Arbitrum One).
    |
    | The facilitator must support this network. The default facilitator
    | settles on testnets only. See "Networks and facilitators" in the README.
    */

    'network' => env('X402_NETWORK', 'eip155:8453'),

    /*
    |--------------------------------------------------------------------------
    | Network slug map
    |--------------------------------------------------------------------------
    |
    | Slugs used in `RequirePayment::using('0.01', 'USDC', 'base')` and the
    | builder's `->onNetwork($slug)` resolve to CAIP-2 chain IDs via this map.
    | Add custom chains here without releasing a new package version. Unknown
    | slugs are passed through verbatim (e.g. raw "eip155:1234").
    */

    'networks' => [
        'base' => 'eip155:8453',
        'base-sepolia' => 'eip155:84532',
        'ethereum' => 'eip155:1',
        'polygon' => 'eip155:137',
        'arbitrum' => 'eip155:42161',
    ],

    /*
    |--------------------------------------------------------------------------
    | Default settlement asset
    |--------------------------------------------------------------------------
    |
    | Used when a route's asset symbol matches `asset.symbol` (or the route
    | omits the asset arg and the default `USDC` matches). Symbols that are
    | NOT listed in `assets` below and NOT equal to `asset.symbol` are
    | rejected with `Unknown x402 asset symbol "..."` — there is no silent
    | fallback to the default block.
    */

    'asset' => [
        'address' => env('X402_ASSET_ADDRESS', '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913'), // USDC on Base
        'symbol' => env('X402_ASSET_SYMBOL', 'USDC'),
        'decimals' => (int) env('X402_ASSET_DECIMALS', 6),
        'eip712' => [
            'name' => env('X402_ASSET_EIP712_NAME', 'USD Coin'),
            'version' => env('X402_ASSET_EIP712_VERSION', '2'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Asset symbol map
    |--------------------------------------------------------------------------
    |
    | When a route picks an asset by symbol via the middleware arg or
    | `->asAsset('PYUSD')`, the lookup hits this table first; the `asset`
    | block above is consulted if the symbol matches `asset.symbol`.
    | Anything else throws — add new entries here before referencing them.
    | Keep address + decimals + eip712 in sync with the on-chain contract
    | for each asset.
    |
    | An entry has one address for all networks, except USDC: a route on
    | another network charges the USDC contract of that network, if php-x402
    | knows it. Give any other token, and USDC on any other network, one
    | entry per network.
    */

    'assets' => [
        'USDC' => [
            'address' => '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913', // USDC on Base
            'decimals' => 6,
            'eip712' => ['name' => 'USD Coin', 'version' => '2'],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Facilitator
    |--------------------------------------------------------------------------
    |
    | The default, https://x402.org/facilitator, settles on testnets only. To
    | take payments on Base mainnet, set the URL of a facilitator that
    | supports it, and its "auth" headers if it needs them.
    |
    | "timeout" is how many seconds to wait for an answer; 0 waits forever. A
    | facilitator can answer only after the transaction is confirmed, so a low
    | value can charge the buyer without an answer. Stay below the time after
    | which your platform stops a request, such as the limit of a Lambda.
    */

    'facilitator' => [
        'url' => env('X402_FACILITATOR_URL', 'https://x402.org/facilitator'),
        'auth' => [
            // 'Authorization' => 'Bearer ' . env('X402_FACILITATOR_TOKEN'),
        ],
        'timeout' => (int) env('X402_FACILITATOR_TIMEOUT', 90),
    ],

    /*
    |--------------------------------------------------------------------------
    | Buyer wallet
    |--------------------------------------------------------------------------
    |
    | Used by Http::withX402() to sign outbound payments.
    |
    | "driver" picks the signer:
    |   - "private_key" — flat hex key from X402_PRIVATE_KEY (default; the
    |     historical behaviour, no migration needed). NEVER commit the key.
    |   - "kms" — sign at a KMS provider so the key never touches PHP.
    |     Requires X402_WALLET_KMS_PROVIDER and the matching SDK in
    |     composer (`composer require aws/aws-sdk-php` for AWS). Adds
    |     50–200ms latency per outbound payment but satisfies SOC2 / FIPS
    |     environments. See README "Wallet drivers" for the full setup.
    */

    'wallet' => [
        'driver' => env('X402_WALLET_DRIVER', 'private_key'),
        'private_key' => env('X402_PRIVATE_KEY'),
        'kms' => [
            'provider' => env('X402_WALLET_KMS_PROVIDER'),
            'aws' => [
                'region' => env('X402_WALLET_AWS_REGION'),
                'key_id' => env('X402_WALLET_AWS_KEY_ID'),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Spending limits
    |--------------------------------------------------------------------------
    |
    | What Http::withX402() may pay. The upstream server picks the price, the
    | token and the network. If no offer is within these limits, the call
    | throws NoPayableOfferException and nothing is signed. The limits are per
    | payment: they do not cap the total.
    |
    | - "max_usd": the most to pay in USDC, in dollars. null = no maximum.
    | - "networks": CAIP-2 identifiers, or names that php-x402 knows, such as
    |   ['base']. null = every EVM network.
    | - "tokens": tokens to pay with besides USDC, each with its maximum in
    |   the token's smallest unit: ['base' => ['0xToken' => '5000000']].
    | - "any_token": also pay with tokens that are not listed. They have no
    |   maximum.
    */

    'spending_limits' => [
        'max_usd' => env('X402_MAX_USD', '1'),
        'networks' => null,
        'tokens' => [],
        'any_token' => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Replay store
    |--------------------------------------------------------------------------
    |
    | Remembers which payments were used, and which are unfinished: pending,
    | stopped by a facilitator error, or for a page that failed. A buyer can
    | send an unfinished payment again. All workers must share this cache
    | store.
    */

    'replay' => [
        'cache_store' => env('X402_REPLAY_CACHE'), // null = default cache store
        'prefix' => 'x402:nonce:',
    ],

    /*
    |--------------------------------------------------------------------------
    | Idempotency / response cache
    |--------------------------------------------------------------------------
    |
    | The `x402.cache` middleware closes the "paid but didn't receive content"
    | gap: if a client's connection drops between facilitator-settle and
    | response-received, the same signed authorization can be retried — the
    | prior 2xx response is replayed from cache instead of hitting the nonce
    | store's replay guard, which answers 400 to a user who already paid.
    |
    | Apply per route, before the payment middleware:
    |
    |     Route::middleware(['x402.cache', RequirePayment::using('0.01')])
    |
    | Only a client that sends the `extensions` of the 402 back gets the page
    | again. They hold a secret; the rest of a payment is public on chain. The
    | x402 v2 clients do this. On v1 the middleware does nothing.
    |
    | TTL must comfortably exceed `replay` TTL so retries past nonce expiry
    | still hit the cache.
    */

    'response_cache' => [
        'cache_store' => env('X402_RESPONSE_CACHE_STORE'), // null = default cache store
        'ttl' => (int) env('X402_RESPONSE_CACHE_TTL', 3600),
        // Bumped to v2 in laravel-x402 0.5.0 — php-x402 0.4.0 changed the
        // IdempotencyKeyBuilder shape (json_encode + [method, resource]
        // mix-in) so 0.3.x snapshots are unreadable on 0.4 reads. The
        // prefix bump leaves stale entries to TTL-evict naturally instead
        // of polluting the new keyspace.
        'prefix' => 'x402:idem:v2:',

        /*
        | Optional: the response headers to keep in the cached snapshot. An
        | array replaces the default list. `null` is php-x402's default
        | (Content-Type, Content-Language, Content-Length,
        | Content-Disposition, Cache-Control, ETag, Last-Modified,
        | Location, X-PAYMENT-RESPONSE, PAYMENT-RESPONSE). To add a header,
        | list the defaults that you need too.
        |
        | The hard-block list (Set-Cookie, Authorization,
        | Proxy-Authorization, Www-Authenticate, Cookie) is enforced
        | upstream regardless and cannot be opted out of.
        */
        'response_headers' => null,
    ],

    /*
    |--------------------------------------------------------------------------
    | Max payment timeout (seconds)
    |--------------------------------------------------------------------------
    |
    | How long a signed payment stays valid. The buyer is charged after the page
    | ran, so this must be longer than your slowest paid page takes. Stay at
    | one day (86400) or below: Http::withX402() refuses a longer offer.
    */

    'max_timeout_seconds' => (int) env('X402_MAX_TIMEOUT', 60),

    /*
    |--------------------------------------------------------------------------
    | Bot detection (x402.bots middleware)
    |--------------------------------------------------------------------------
    |
    | The `x402.bots` middleware charges only requests whose User-Agent
    | matches a known AI agent / scraper pattern. Humans pass through free.
    |
    | - "patterns": full override of the built-in list. Leave null to use
    |   the curated default (see X402\Server\BotDetector).
    | - "extra_patterns": appended to the active list — useful for adding
    |   one-off agents without redefining the entire set.
    */

    'bots' => [
        'patterns' => null,
        'extra_patterns' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limit (throttle:x402)
    |--------------------------------------------------------------------------
    |
    | Default named limiter shipped by the package. Apply to gated routes via
    | `->middleware(['throttle:x402', RequirePayment::using('0.01')])` to cap
    | unpaid 402 floods. Set `per_minute => 0` to disable the named limiter
    | entirely (host registers its own under the same key).
    */

    'rate_limit' => [
        'per_minute' => (int) env('X402_RATE_LIMIT_PER_MINUTE', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Payment history persistence
    |--------------------------------------------------------------------------
    |
    | Off by default — opt in by setting `X402_HISTORY=true` AND publishing
    | the migration: `php artisan vendor:publish --tag=x402-migrations`.
    |
    | When enabled, the package's RecordPayment listener keeps one row per
    | payment in `x402_payments`. PaymentSettled, PaymentPending and
    | PaymentRejected events create or update it.
    | Rows survive the request boundary and queue serialisation so hosts
    | get a durable audit trail with no glue code.
    |
    | - "queue": dispatch the listener on a named queue. Null = sync (write
    |   happens in the request lifecycle). Set to a queue name to defer the
    |   write — recommended for p99-sensitive endpoints, and because a queue
    |   can retry a failed write. A failed sync write is reported as a
    |   PaymentListenerException, and the buyer still gets the content.
    | - "connection": separate analytics DB. Null = default connection.
    | - "table": override the table name. Match the migration.
    */

    'history' => [
        'enabled' => (bool) env('X402_HISTORY', false),
        'queue' => env('X402_HISTORY_QUEUE'),
        'connection' => env('X402_HISTORY_CONNECTION'),
        'table' => env('X402_HISTORY_TABLE', 'x402_payments'),
    ],

];
