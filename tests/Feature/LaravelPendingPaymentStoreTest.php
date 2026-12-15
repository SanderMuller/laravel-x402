<?php

declare(strict_types=1);

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\NullStore;
use Illuminate\Cache\Repository;
use Illuminate\Cache\SessionStore;
use Illuminate\Contracts\Session\Session;
use X402\Laravel\Cache\LaravelPendingPaymentStore;

it('gives a remembered payment back once', function (): void {
    $store = new LaravelPendingPaymentStore(new Repository(new ArrayStore()));

    $store->remember('payment', 'state', 60);

    expect($store->take('other'))->toBeNull()
        ->and($store->take('payment'))->toBe('state')
        ->and($store->take('payment'))->toBeNull();
});

it('forgets a payment after its TTL', function (): void {
    $store = new LaravelPendingPaymentStore(new Repository(new ArrayStore()));

    $store->remember('payment', 'state', 60);
    $this->travel(61)->seconds();

    expect($store->take('payment'))->toBeNull();
});

it('gives a payment to one of two requests that arrive together', function (int $interruptedRead): void {
    $cache = new class extends ArrayStore {
        public int $reads = 0;

        public ?Closure $onRead = null;

        public function get(mixed $key): mixed
        {
            $value = parent::get($key);
            $this->reads++;

            if ($this->onRead instanceof Closure) {
                ($this->onRead)($this->reads);
            }

            return $value;
        }

        // The database driver does not tell whether the entry still existed.
        public function forget(mixed $key): bool
        {
            parent::forget($key);

            return true;
        }
    };

    $store = new LaravelPendingPaymentStore(new Repository($cache));
    $store->remember('payment', 'state', 60);

    // The second request runs while the first one is between two cache calls.
    $taken = new ArrayObject();
    $cache->onRead = function (int $read) use ($cache, $store, $interruptedRead, $taken): void {
        if ($read === $interruptedRead) {
            $cache->onRead = null;
            $taken->append($store->take('payment'));
        }
    };
    $taken->append($store->take('payment'));

    expect($taken->getArrayCopy())->toEqualCanonicalizing(['state', null]);
})->with([1, 2]);

it('works on a cache store without locks', function (): void {
    $store = new LaravelPendingPaymentStore(new Repository(new SessionStore(resolve(Session::class))));

    $store->remember('payment', 'state', 60);

    expect($store->take('payment'))->toBe('state')
        ->and($store->take('payment'))->toBeNull();
});

it('does not give a payment that the cache cannot delete', function (): void {
    $cache = new class extends ArrayStore {
        public function forget(mixed $key): bool
        {
            return false;
        }
    };
    $store = new LaravelPendingPaymentStore(new Repository($cache));

    $store->remember('payment', 'state', 60);

    expect($store->take('payment'))->toBeNull();
});

it('throws when the cache does not store the payment', function (): void {
    new LaravelPendingPaymentStore(new Repository(new NullStore()))->remember('payment', 'state', 60);
})->throws(RuntimeException::class);
