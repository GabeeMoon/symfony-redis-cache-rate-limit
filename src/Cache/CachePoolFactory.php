<?php
namespace App\Cache;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Adapter\TagAwareAdapter;
/**
 * Builds a tag-aware PSR-6 pool.
 * With REDIS_DSN set (e.g. redis://127.0.0.1:6379) the pool is Redis-backed
 * through Symfony Cache's RedisAdapter; without it, it falls back to the
 * filesystem adapter so the app runs anywhere. The behaviour (TTL, tags,
 * invalidation) is identical either way; only the storage changes.
 */
final class CachePoolFactory
{
    public function __construct(private string $redisDsn, private string $cacheDir) {}
    public function create(string $namespace): TagAwareAdapter
    {
        if ('' !== $this->redisDsn) {
            $pool = new RedisAdapter(RedisAdapter::createConnection($this->redisDsn), $namespace);
        } else {
            $pool = new FilesystemAdapter($namespace, 0, $this->cacheDir);
        }
        return new TagAwareAdapter($pool);
    }
    public function adapterName(): string { return '' !== $this->redisDsn ? 'redis' : 'filesystem (fallback, REDIS_DSN not set)'; }
}
