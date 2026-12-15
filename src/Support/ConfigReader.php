<?php

declare(strict_types=1);

namespace X402\Laravel\Support;

use Illuminate\Contracts\Config\Repository;
use X402\Client\SpendingLimits;
use X402\Protocol\Version;

/**
 * Type-narrowing wrapper around `Illuminate\Contracts\Config\Repository`.
 *
 * Centralises the `config()->get()` → mixed → typed conversion so callers
 * can write `ConfigReader::string($config, 'x402.recipient')` instead of
 * `(string) $config->get('x402.recipient')` (which PHPStan rejects at
 * level max because the config value is genuinely mixed).
 */
final class ConfigReader
{
    public static function string(Repository $config, string $key, string $default = ''): string
    {
        $value = $config->get($key, $default);

        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }

        return $default;
    }

    public static function stringOrNull(Repository $config, string $key): ?string
    {
        $value = $config->get($key);

        return is_string($value) ? $value : null;
    }

    public static function int(Repository $config, string $key, int $default = 0): int
    {
        $value = $config->get($key, $default);

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            return (int) $value;
        }

        return $default;
    }

    /**
     * @return array<string, mixed>
     */
    public static function array(Repository $config, string $key): array
    {
        $value = $config->get($key);

        if (! is_array($value)) {
            return [];
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * The protocol version this app serves. The enforcer, the facilitator
     * client and the response cache all read it here: a payment that arrives
     * in one version cannot be settled or replayed in the other.
     */
    public static function protocolVersion(Repository $config): Version
    {
        return Version::from(self::string($config, 'x402.version', Version::V2->value));
    }

    /**
     * What `Http::withX402()` may pay. A wrong value must never widen the
     * limits: it throws, or it allows less.
     */
    public static function spendingLimits(Repository $config): SpendingLimits
    {
        $maxUsd = $config->get('x402.spending_limits.max_usd', SpendingLimits::DEFAULT_MAX_USD);
        $networks = $config->get('x402.spending_limits.networks');

        $tokens = [];

        foreach (self::array($config, 'x402.spending_limits.tokens') as $network => $maximums) {
            foreach (is_array($maximums) ? $maximums : [] as $token => $maximum) {
                $tokens[$network][(string) $token] = is_int($maximum) || is_string($maximum) ? (string) $maximum : '';
            }
        }

        return new SpendingLimits(
            maxUsd: $maxUsd === null ? null : self::string($config, 'x402.spending_limits.max_usd', SpendingLimits::DEFAULT_MAX_USD),
            networks: $networks === null ? null : array_values(array_filter((array) $networks, is_string(...))),
            tokens: $tokens,
            anyToken: $config->get('x402.spending_limits.any_token') === true,
        );
    }

    /**
     * Returns a list of strings from config, preserving the null-vs-empty
     * distinction: `null` (key absent / non-array value) and `[]` (explicit
     * empty list) are different signals callers may want to act on.
     *
     * @return ?list<string>
     */
    public static function stringListOrNull(Repository $config, string $key): ?array
    {
        $value = $config->get($key);

        if (! is_array($value)) {
            return null;
        }

        return array_values(array_filter($value, is_string(...)));
    }
}
