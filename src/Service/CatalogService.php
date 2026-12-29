<?php
namespace App\Service;
use App\Entity\Product;
use App\Repository\ProductRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;
/**
 * Read-through cache for the product catalog.
 * Every cached entry carries the "products" tag, so any write invalidates
 * the list and item entries in one call instead of tracking keys by hand.
 */
final class CatalogService
{
    public function __construct(
        private ProductRepository $products,
        private EntityManagerInterface $em,
        private TagAwareCacheInterface $cache,
        private CacheItemPoolInterface $statsPool,
        private int $ttlSeconds,
        private int $missDelayMs,
    ) {}
    /** @return array{0: array, 1: bool} [payload, wasHit] */
    public function list(?string $category): array
    {
        $key = 'products.list.'.($category ?: 'all');
        $item = $this->cache->getItem($key);
        if ($item->isHit()) { $this->bump('hits'); return [$item->get(), true]; }
        $this->bump('misses');
        $this->simulateSlowOrigin();
        $data = array_map(fn (Product $p) => $p->toArray(), $this->products->findCatalog($category));
        $item->set($data)->expiresAfter($this->ttlSeconds)->tag('products');
        $this->cache->save($item);
        return [$data, false];
    }
    /** @return array{0: ?array, 1: bool} */
    public function get(int $id): array
    {
        $item = $this->cache->getItem('products.item.'.$id);
        if ($item->isHit()) { $this->bump('hits'); return [$item->get(), true]; }
        $this->bump('misses');
        $this->simulateSlowOrigin();
        $product = $this->products->find($id);
        if (!$product) { return [null, false]; }
        $data = $product->toArray();
        $item->set($data)->expiresAfter($this->ttlSeconds)->tag('products');
        $this->cache->save($item);
        return [$data, false];
    }
    public function create(array $input): Product
    {
        $p = new Product($input['sku'], $input['name'], $input['category'], (int) $input['priceCents'], (int) ($input['stock'] ?? 0));
        $this->em->persist($p); $this->em->flush();
        $this->invalidate();
        return $p;
    }
    public function updatePrice(int $id, int $priceCents): ?Product
    {
        $p = $this->products->find($id);
        if (!$p) { return null; }
        $p->setPriceCents($priceCents); $this->em->flush();
        $this->invalidate();
        return $p;
    }
    public function delete(int $id): bool
    {
        $p = $this->products->find($id);
        if (!$p) { return false; }
        $this->em->remove($p); $this->em->flush();
        $this->invalidate();
        return true;
    }
    public function invalidate(): void { $this->cache->invalidateTags(['products']); }
    public function stats(): array
    {
        return ['hits' => $this->counter('hits'), 'misses' => $this->counter('misses'), 'ttlSeconds' => $this->ttlSeconds];
    }
    public function resetStats(): void { $this->statsPool->deleteItems(['stats.hits', 'stats.misses']); }
    private function bump(string $name): void
    {
        $item = $this->statsPool->getItem('stats.'.$name);
        $item->set(($item->isHit() ? (int) $item->get() : 0) + 1);
        $this->statsPool->save($item);
    }
    private function counter(string $name): int
    {
        $item = $this->statsPool->getItem('stats.'.$name);
        return $item->isHit() ? (int) $item->get() : 0;
    }
    /** Demo only: makes a cache miss visibly slower than a hit, like a real origin query under load. */
    private function simulateSlowOrigin(): void
    {
        if ($this->missDelayMs > 0) { usleep($this->missDelayMs * 1000); }
    }
}
