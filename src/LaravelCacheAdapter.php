<?php

declare(strict_types=1);

namespace Efac\Laravel;

use DateInterval;
use Illuminate\Contracts\Cache\Repository;
use Psr\SimpleCache\CacheInterface;

/**
 * Adapts an Illuminate cache repository to PSR-16.
 *
 * Written by hand rather than relying on the framework's own PSR-16
 * conformance, which has shifted between major versions. Thirty lines that
 * cannot drift as Illuminate's cache contract moves under Laravel 12 (the
 * only major version this bridge targets — see composer.json).
 */
final class LaravelCacheAdapter implements CacheInterface
{
    public function __construct(private readonly Repository $cache)
    {
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->cache->get($key, $default);
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        if ($ttl === null) {
            return $this->cache->forever($key, $value);
        }

        return $this->cache->put($key, $value, $ttl);
    }

    public function delete(string $key): bool
    {
        return $this->cache->forget($key);
    }

    public function clear(): bool
    {
        return $this->cache->clear();
    }

    /**
     * @param  iterable<string>        $keys
     * @return iterable<string, mixed>
     */
    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        foreach ($keys as $key) {
            yield $key => $this->get($key, $default);
        }
    }

    /** @param iterable<string, mixed> $values */
    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        $ok = true;
        foreach ($values as $key => $value) {
            $ok = $this->set($key, $value, $ttl) && $ok;
        }

        return $ok;
    }

    /** @param iterable<string> $keys */
    public function deleteMultiple(iterable $keys): bool
    {
        $ok = true;
        foreach ($keys as $key) {
            $ok = $this->delete($key) && $ok;
        }

        return $ok;
    }

    public function has(string $key): bool
    {
        return $this->cache->has($key);
    }
}
