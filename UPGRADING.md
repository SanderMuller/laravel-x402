# Upgrading

## From 0.9.0 to 0.9.1

### `x402.cache` needs protocol v2

It now gives a page again only for a payment that sends the `extensions` of the
402 back. They hold a random token; the rest of a payment is public on chain. x402
v2 clients send them back, and so does `Http::withX402()` since 0.9.1.

Protocol v1 has no `extensions`. On v1 the middleware does nothing, and a payment
that is sent again gets a 400.

If a test sends the same payment twice through `x402.cache`, put the `extensions`
of a 402 from your route in that payment.

### A failed settlement can answer 400

When the transaction failed, or its nonce is used, the buyer may have been charged.
Your route now answers 400 instead of 402, because a 402 makes clients pay again.
See [Unfinished payments](README.md#unfinished-payments).

## From 0.8.x to 0.9.0

### The buyer is charged after your controller succeeds

Before, the buyer was charged and then your controller ran, so a 404, 422 or 500
cost money. Now the payment is checked, your controller runs, and the buyer is
charged if the page did not fail. See
[When the buyer is charged](README.md#when-the-buyer-is-charged).

- **`$request->x402Settle()` is gone.** There is no receipt yet when your
  controller runs. Use `$request->x402Verify()` to see who pays, and the
  `PaymentSettled` event for the transaction.
- **`PaymentSettled` listeners now run after your controller.** Check
  controllers that read something a listener wrote.
- **Your controller runs before the buyer has paid.** The charge can still fail.
  Move work that cannot be undone to a `PaymentSettled` listener, also giving
  access through a session, a cookie, the cache or the database.
- **Your controller must return its response.** Output that it sends itself, with
  `echo`, `exit` or `response()->send()`, reaches the buyer before the charge.
- If a page can take longer than 60 seconds, raise `X402_MAX_TIMEOUT`.

```diff
-$payer = $request->x402Settle()?->payer;
+$payer = $request->x402Verify()?->payer;
```

### Your routes serve protocol v2 by default

`x402.version` now defaults to `v2`. The middleware, the facilitator client
and the `x402.cache` middleware all use it.

| | v1 | v2 |
|---|---|---|
| Challenge | JSON body | `PAYMENT-REQUIRED` header, empty body |
| Payment | `X-PAYMENT` | `PAYMENT-SIGNATURE` |
| Receipt | `X-PAYMENT-RESPONSE` | `PAYMENT-RESPONSE` |

A v2 route ignores `X-PAYMENT` and answers 402, so buyers need a client that
speaks v2.

**If you published the config, you are still on v1.** Your copy has
`env('X402_VERSION', 'v1')`. Set `X402_VERSION=v2`, or change the fallback in
`config/x402.php`.

In tests that send a payment or read a challenge:

- send `PAYMENT-SIGNATURE` instead of `X-PAYMENT`
- decode the challenge from the `PAYMENT-REQUIRED` header (base64 JSON)
- read the price from `amount` instead of `maxAmountRequired`
- read the route's description from `resource.description`

### Staying on v1

v1 facilitators know networks by name (`base`, `base-sepolia`) and refuse
CAIP-2 identifiers (`eip155:8453`). The shipped `networks` map turns every name
into an identifier, so v1 needs three settings:

```dotenv
X402_VERSION=v1
X402_NETWORK=base
```

```php
// config/x402.php
'networks' => [],   // send the names as they are
```

Use names in your routes too: `RequirePayment::using('0.01', network: 'base')`.

The `x402.cache` middleware does nothing on v1 since 0.9.1.

### Pass the version if you build `CoinbaseFacilitator` yourself

`CoinbaseFacilitator` and `PaymentResponseCacheOptions` in `php-x402` also
default to v2 now. If you construct either one, for example in a custom
`FacilitatorResolver`, pass the version your routes serve. A v1 route with a v2
facilitator client cannot settle.

```diff
 new CoinbaseFacilitator(
     // ...
+    version: Version::from(config('x402.version')),
 );
```

### `Http::withX402()` follows the upstream server

- `x402.version` no longer affects outbound payments. A 402 with a
  `PAYMENT-REQUIRED` header is paid in v2, any other 402 in v1.
- `validAfter` and `validBefore` are sent as decimal strings, and v2 payments
  include `accepted`. Payments without these were refused.
- Offers that name the network by slug, or that leave out `extra.name`, now get
  a valid signature.

### `Http::withX402()` has spending limits

It now pays at most $1 per payment, and only in USDC. It pays the first offer
within the limits that it can sign, instead of always the first offer. If there
is none, it throws `X402\Exceptions\NoPayableOfferException` (an
`X402Exception`) before signing.

It also skips an offer whose payment stays valid for more than one day.

If you pay more than $1 per call, raise the maximum. This also works with a
published config that has no `spending_limits` yet:

```dotenv
X402_MAX_USD=5
```

If you pay in another token, or want to restrict the networks, add the
`spending_limits` block from the shipped `config/x402.php` to your config.

### Buyers can finish a payment

- A pending settlement now gets a 202 with the transaction. It got a 402, which
  told the buyer to pay again.
- After a 202, a facilitator error or a page that failed, the buyer can send the
  same payment again. That got a 400. See
  [Unfinished payments](README.md#unfinished-payments) for how long.
- A pending settlement dispatches the new `PaymentPending` event instead of
  `PaymentRejected`. If you alert on `PaymentRejected`, read the note under
  [Events](README.md#events).
- With payment history on, `x402_payments.status` can now be `pending`. There is
  no migration. Check code that assumes a row is `settled` or `rejected`.

### An error in a payment listener no longer costs the buyer the content

An exception in a `PaymentSettled` listener, or in the payment history, gave a
buyer who had already paid a 500. The buyer now gets the content, and Laravel
reports a `PaymentListenerException`. See [Events](README.md#events).

A test that relied on the 500 to notice a broken listener now passes. Call
`Exceptions::fake()` first, and `Exceptions::assertNothingReported()` at the end.

### `RequirePayment` has new dependencies

If you build `RequirePayment` by hand, add the new `PendingPaymentStoreContract`
and `PaymentContextRegistry` arguments, or use `app(RequirePayment::class)`.

### `X402::capturePaymentContext()` runs before your controller

Your closure now runs once for every request to a paid route, also when the
request has no payment. It ran for the facilitator calls only. This way
`user_id` is still right when your controller logs the user out.

### The payment history uses the queue you configured

`X402_HISTORY_QUEUE` was ignored: the jobs went to the default queue. They now go
to the queue you set. Without a worker for that queue, no history is written, so
add it to your worker before you deploy:

```bash
php artisan queue:work --queue=default,payments   # your X402_HISTORY_QUEUE
```

### The deprecated `BotDetector` and `FakeFacilitator` are gone

Both were deprecated in 0.5.0. Use the `php-x402` classes, which have the same
methods:

```diff
-use X402\Laravel\Detection\BotDetector;
+use X402\Server\BotDetector;

-use X402\Laravel\Testing\FakeFacilitator;
+use X402\Testing\FakeFacilitator;
```

### USDC follows the network of the route

A route on another network used to offer the Base mainnet USDC address, which
nobody could pay. It now offers the USDC contract of its own network. This
applies when the configured address is USDC on a different network. Other
tokens, and USDC entries that already match the network, do not change.

### Check your facilitator

The default facilitator settles on testnets only, and routes charge on Base
mainnet unless you set a network. See
[Networks and facilitators](README.md#networks-and-facilitators).

### `php-x402` floor bumped to `^0.9.2`

Your routes also get these changes:

- A payment for less than the price gets a 400, also when your facilitator would
  accept it. So does a v2 payment whose `accepted` offer has another amount, asset
  or `payTo` than yours. Check tests that sign with a fixed amount.
- A HEAD request is never charged. It gets a 402, even with a payment.
- A payment header with JSON that is not an object gets a 400.
- A payment that stays valid for more than 30 days gets a 400, because not every
  cache can remember it that long. Check tests that sign with a `validBefore` far
  in the future, such as `9999999999`.

See the
[`php-x402` upgrade notes](https://github.com/SanderMuller/php-x402/blob/main/UPGRADING.md#from-08x-to-090)
for the rest. Its new cache key prefixes do not affect you: this package sets
its own.

## From 0.7.x to 0.8.0

`0.8.0` raises the platform floor. No adapter API changed, but the
package no longer installs on the versions below.

### PHP 8.4 and Laravel 12 are the new minimum

`require.php` moved from `^8.3` to `^8.4`, and `illuminate/*` from
`^11.0|^12.0` to `^12.0||^13.0`. Laravel 11 is gone: `laravel/pao`
(the agent-output tooling the dev setup depends on) conflicts with
`laravel/framework <12.0`, and Pest 5 — which the test suite now runs
on — requires PHP `^8.4`.

Staying on PHP 8.3 or Laravel 11? Pin `sandermuller/laravel-x402:^0.7.0`
and upgrade the platform before moving on.

Laravel 12 remains supported in `require` but the CI matrix exercises
Laravel 13 only: Pest 5 needs `symfony/process ^8.1` while Testbench 10
pins `^7.2`, so the two cannot be installed together. Report anything
that breaks on Laravel 12 and it will be treated as a bug.

### Typed public constants

Three public constants gained declared types (PHP 8.3 typed constants):

```php
X402\Laravel\Models\Payment::STATUS_SETTLED       // now: public const string
X402\Laravel\Models\Payment::STATUS_REJECTED      // now: public const string
X402\Laravel\Http\Middleware\MiddlewareSpec::TOKEN_PREFIX  // now: public const string
X402\Laravel\Detection\BotDetector::DEFAULT_PATTERNS        // now: public const array
```

Reading them is unaffected. A subclass that redeclares one must now use
a compatible type.

## From 0.4.x to 0.5.0

`0.5.0` ships two intentional breaking changes. Both surface at runtime
on first request after upgrade, not at boot — exercise the gated routes
in CI before deploying.

### `MiddlewareSpec` is now immutable

Fluent setters on `MiddlewareSpec` (`payTo`, `onNetwork`, `asAsset`,
`describing`, `skipWhen`) return a new instance instead of mutating
`$this`. The README chaining pattern continues to work bit-for-bit:

```php
Route::middleware(RequirePayment::using('0.01')->payTo('0x...')->describing('Premium'));
```

What breaks:

- **Discarded return values become silent no-ops.** Audit for:
  ```php
  $spec = RequirePayment::using('0.01');
  $spec->payTo($address);                      // <-- value discarded
  Route::get('/x', X)->middleware($spec);
  ```
  Fix by chaining or assigning: `$spec = $spec->payTo($address);`.
- **Direct property writes raise `Error: Cannot modify readonly property`.**
  Search call sites for assignments to `MiddlewareSpec::$amount`,
  `$asset`, `$network`, `$payTo`, `$description`, `$skipWhen` —
  rewrite to use the fluent setters.

### `PaymentSettled` / `PaymentRejected` constructors gained three fields

Both events now carry the original challenge, the client signature, and
a host-supplied per-request context array — needed by the new payment
history listener and by webhook-driven settlement paths.

```diff
 final readonly class PaymentSettled
 {
     public function __construct(
         public SettleResult $result,
         public string $resource,
+        public ?PaymentRequired $challenge = null,
+        public ?PaymentSignature $signature = null,
+        public array $context = [],
     ) {}
 }

 final readonly class PaymentRejected
 {
     public function __construct(
         public string $reason,
         public string $resource,
+        public ?PaymentRequired $challenge = null,
+        public ?PaymentSignature $signature = null,
+        public array $context = [],
     ) {}
 }
```

What breaks:

- **Listeners that destructure event constructors positionally** must
  add the new defaulted parameters. Listeners that read the named
  public properties (`$event->resource`, `$event->reason`, etc.)
  continue to work without change.
- **Custom `PaymentRejected` instantiations in tests** must either
  pass `null` for the three new fields or rely on the defaults.

The new fields are nullable on purpose — async webhook dispatch paths
(see `inbound-async-settlement-webhook.md`) cannot reconstruct the
original challenge / signature, so the history listener falls back to
row lookup by `nonce` when `$challenge === null`.

### Optional: payment history persistence

`0.5.0` ships a publishable migration + `Payment` Eloquent model + a
default listener that records every settlement and rejection. **Off by
default** — no migration is run unless you opt in:

```bash
php artisan vendor:publish --tag=x402-migrations
php artisan migrate
```

```php
// config/x402.php
'history' => [
    'enabled' => env('X402_HISTORY', true),
    'queue' => env('X402_HISTORY_QUEUE', null), // null = sync
    'connection' => null,
    'table' => 'x402_payments',
],
```

If you do not enable history, no listener is registered and no row is
written — the only effect of the upgrade on a non-history app is the
event-payload constructor break above.

### `X402::capturePaymentContext()` and `X402::resourceFormatter()`

New facade methods. Register once from a service provider's `boot()`
to attach per-request context to every payment event, or rewrite the
`resource` URL to a stable identifier (route name, etc.). See README's
"Payment history" recipe.

### `php-x402` floor bumped to `^0.4` — three knock-on changes

`composer.json` now requires `sandermuller/php-x402: ^0.4`. Three
runtime knock-ons:

1. **`x402.cache` keyspace bumped: `x402:idem:` → `x402:idem:v2:`.**
   Upstream's `IdempotencyKeyBuilder` switched the join from
   `implode('|')` to `json_encode` (closes a delimiter-collision
   surface) AND mixed `[method, resolved-resource]` into the cache
   scope (closes a cross-route replay vector). 0.4 readers cannot
   read 0.3 entries — the prefix bump leaves stale Redis entries to
   TTL-evict naturally instead of polluting the new keyspace. Hosts
   that override `x402.response_cache.prefix` to a custom value
   should likewise bump theirs (e.g. `myapp:x402:idem:` →
   `myapp:x402:idem:v2:`) — otherwise their cache will return stale
   misses for the upgrade window.
2. **Route-aware cache scoping is now the default.** The service-
   provider binding for `PaymentResponseCache` passes a
   `resourceResolver:` closure that prefers `Route::current()?->getName()`
   over the raw URI path. Two retries against the same named route
   share cached responses **even with different query strings** —
   normally what you want. **Caveat**: pricing-equivalent named
   routes that share a name will collide in the cache. If
   `articles.show` charges differently per query parameter, either
   strip the closure (rebind `PaymentResponseCache` without the
   resolver in your service provider) or rename the routes to
   reflect the pricing surface.
3. **Custom `SchemeContract` impls on `eip155:*` lose in-process
   replay protection unless they implement `ReplayKeyExtractor`.**
   The 0.3 BC fallback was dropped in `php-x402 0.4` (no deprecation
   hop shipped — pre-1.0 semver allowed the direct break). Built-in
   `exact` scheme is unaffected; bespoke `eip155` schemes need
   migration. See `php-x402`'s `UPGRADING.md` for the diff. No
   `BC fallback in use` log marker shipped, so grep your custom
   schemes for `SchemeContract` implementations on `eip155:*` and
   add `implements ReplayKeyExtractor` + the `replayKey()` method.

### Three internal helpers moved upstream — local FQCNs deprecated

`0.5.0` lifts three `X402\Laravel\…` classes into `sandermuller/php-x402`
`^0.5`. The local FQCNs continue to work for one minor but are marked
`@deprecated` and will be removed in `0.6.0`. Migrate your `use`
statements when convenient.

| Local (deprecated)                           | Upstream (canonical)                |
|----------------------------------------------|--------------------------------------|
| `X402\Laravel\Support\PriceParser`           | `X402\Support\PriceParser`           |
| `X402\Laravel\Detection\BotDetector`         | `X402\Server\BotDetector`            |
| `X402\Laravel\Testing\FakeFacilitator`       | `X402\Testing\FakeFacilitator`       |

`X402::fake()` already returns the upstream `FakeFacilitator` directly
in 0.5.0 — adopters who relied on `$fake = X402::fake();` (no type-hint)
need no change; adopters with a typed `\X402\Laravel\Testing\FakeFacilitator $fake`
parameter type-hint should rewrite to the upstream FQCN in the same
commit. Public API of the wrapper is identical to the upstream class,
so `$fake->rejectVerify(...)` / `$fake->failSettle(...)` /
`$fake->assertSettled(...)` etc. all work either way.

`PriceParser`'s upstream version became strict-by-default in
`php-x402` 0.5.1 (negative amounts and decimal-overflow now throw;
opt-in flags `allowNegative: true` / `truncate: true` recover the
pre-0.5.1 looser behaviour). If you were calling our local
`X402\Laravel\Support\PriceParser::toAtomic()` with anything other
than a non-negative `^\d+(\.\d+)?$` string, audit before bumping.
