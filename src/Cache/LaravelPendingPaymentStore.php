<?php

declare(strict_types=1);

namespace X402\Laravel\Cache;

use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use RuntimeException;
use X402\Replay\PendingPaymentStoreContract;

/**
 * Remembers unfinished payments in Illuminate's cache repository, so a buyer
 * can send the same payment again.
 *
 * `take()` reads and then deletes, so it holds a lock around both.
 * On a cache driver without locks, such as `apc`, two requests that arrive
 * together can both get the content for one payment.
 */
final readonly class LaravelPendingPaymentStore implements PendingPaymentStoreContract
{
    private const int LOCK_SECONDS = 10;

    public function __construct(
        private CacheRepository $cache,
        private string $prefix = 'x402:pending:',
    ) {}

    public function remember(string $key, string $state, int $ttlSeconds): void
    {
        if (! $this->cache->put($this->prefix . $key, $state, $ttlSeconds)) {
            throw new RuntimeException('The cache did not store the unfinished payment.');
        }
    }

    public function take(string $key): ?string
    {
        $key = $this->prefix . $key;

        // True for almost every payment, so do not lock for it.
        if ($this->cache->get($key) === null) {
            return null;
        }

        $store = $this->cache->getStore();

        if (! $store instanceof LockProvider) {
            return $this->pull($key);
        }

        $lock = $store->lock($key . ':lock', self::LOCK_SECONDS);

        // Another request is taking this payment right now.
        if ($lock->get() !== true) {
            return null;
        }

        try {
            return $this->pull($key);
        } finally {
            $lock->release();
        }
    }

    private function pull(string $key): ?string
    {
        $state = $this->cache->get($key);

        // An entry that stays in the cache could be taken again.
        return is_string($state) && $this->cache->forget($key) ? $state : null;
    }
}
