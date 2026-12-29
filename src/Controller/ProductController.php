<?php
namespace App\Controller;
use App\Cache\CachePoolFactory;
use App\Service\CatalogService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
final class ProductController extends AbstractController
{
    public function __construct(private CatalogService $catalog, private CachePoolFactory $pools, private int $rateLimit) {}
    #[Route('/api/products', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $start = microtime(true);
        [$data, $hit] = $this->catalog->list($request->query->get('category'));
        return $this->withCacheHeaders(new JsonResponse(['data' => $data, 'count' => \count($data)]), $hit, $start);
    }
    #[Route('/api/products/{id}', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function get(int $id): JsonResponse
    {
        $start = microtime(true);
        [$data, $hit] = $this->catalog->get($id);
        if (null === $data) { return new JsonResponse(['error' => 'not_found'], 404); }
        return $this->withCacheHeaders(new JsonResponse(['data' => $data]), $hit, $start);
    }
    #[Route('/api/products', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $input = json_decode($request->getContent(), true) ?? [];
        foreach (['sku', 'name', 'category', 'priceCents'] as $field) {
            if (!isset($input[$field]) || '' === $input[$field]) {
                return new JsonResponse(['error' => 'validation', 'message' => $field.' is required'], 422);
            }
        }
        try { $product = $this->catalog->create($input); }
        catch (\Doctrine\DBAL\Exception\UniqueConstraintViolationException) {
            return new JsonResponse(['error' => 'conflict', 'message' => 'sku already exists'], 409);
        }
        return new JsonResponse(['data' => $product->toArray(), 'cacheInvalidated' => true], 201);
    }
    #[Route('/api/products/{id}', methods: ['PATCH'], requirements: ['id' => '\d+'])]
    public function update(int $id, Request $request): JsonResponse
    {
        $input = json_decode($request->getContent(), true) ?? [];
        if (!isset($input['priceCents'])) { return new JsonResponse(['error' => 'validation', 'message' => 'priceCents is required'], 422); }
        $product = $this->catalog->updatePrice($id, (int) $input['priceCents']);
        if (!$product) { return new JsonResponse(['error' => 'not_found'], 404); }
        return new JsonResponse(['data' => $product->toArray(), 'cacheInvalidated' => true]);
    }
    #[Route('/api/products/{id}', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function delete(int $id): JsonResponse
    {
        if (!$this->catalog->delete($id)) { return new JsonResponse(['error' => 'not_found'], 404); }
        return new JsonResponse(['deleted' => true, 'cacheInvalidated' => true]);
    }
    #[Route('/api/cache/invalidate', methods: ['POST'])]
    public function invalidate(): JsonResponse
    {
        $this->catalog->invalidate();
        return new JsonResponse(['invalidated' => true, 'tag' => 'products']);
    }
    #[Route('/api/stats', methods: ['GET'])]
    public function stats(): JsonResponse
    {
        return new JsonResponse($this->catalog->stats() + [
            'cacheAdapter' => $this->pools->adapterName(),
            'rateLimitPerMinute' => $this->rateLimit,
        ]);
    }
    private function withCacheHeaders(JsonResponse $response, bool $hit, float $start): JsonResponse
    {
        $response->headers->set('X-Cache', $hit ? 'HIT' : 'MISS');
        $response->headers->set('X-Response-Time-Ms', (string) round((microtime(true) - $start) * 1000, 1));
        return $response;
    }
}
