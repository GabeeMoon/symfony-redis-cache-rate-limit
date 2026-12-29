<?php
namespace App\Tests\Functional;

use App\Entity\Product;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class CatalogApiTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $container = static::getContainer();
        $em = $container->get(EntityManagerInterface::class);
        $tool = new SchemaTool($em);
        $meta = $em->getMetadataFactory()->getAllMetadata();
        try { $tool->dropSchema($meta); } catch (\Throwable) {}
        $tool->createSchema($meta);
        $em->persist(new Product('KB-001', 'Mechanical Keyboard', 'peripherals', 34900, 42));
        $em->persist(new Product('MN-003', '27" 4K Monitor', 'displays', 189900, 15));
        $em->flush();
        $container->get('cache.catalog')->clear();
        $container->get('cache.rate_limit')->clear();
    }

    private function get(string $uri, array $headers = []): array
    {
        $this->client->request('GET', $uri, [], [], $headers);
        $response = $this->client->getResponse();
        return [$response, json_decode($response->getContent(), true) ?? []];
    }

    public function testFirstListIsMissSecondIsHit(): void
    {
        [$r1, $b1] = $this->get('/api/products');
        self::assertSame(200, $r1->getStatusCode());
        self::assertSame('MISS', $r1->headers->get('X-Cache'));
        self::assertSame(2, $b1['count']);
        self::assertNotNull($r1->headers->get('X-Response-Time-Ms'));

        [$r2, $b2] = $this->get('/api/products');
        self::assertSame('HIT', $r2->headers->get('X-Cache'));
        self::assertSame($b1['data'], $b2['data']);
    }

    public function testCategoryFilterIsCachedSeparately(): void
    {
        [$r1, $b1] = $this->get('/api/products?category=displays');
        self::assertSame('MISS', $r1->headers->get('X-Cache'));
        self::assertSame(1, $b1['count']);
        self::assertSame('displays', $b1['data'][0]['category']);

        [$r2] = $this->get('/api/products?category=displays');
        self::assertSame('HIT', $r2->headers->get('X-Cache'));

        [$r3] = $this->get('/api/products');
        self::assertSame('MISS', $r3->headers->get('X-Cache'), 'full list has its own cache entry');
    }

    public function testWriteInvalidatesCache(): void
    {
        $this->get('/api/products');
        [$warm] = $this->get('/api/products');
        self::assertSame('HIT', $warm->headers->get('X-Cache'));

        $this->client->request('POST', '/api/products', [], [], ['CONTENT_TYPE' => 'application/json'],
            json_encode(['sku' => 'MS-002', 'name' => 'Wireless Mouse', 'category' => 'peripherals', 'priceCents' => 12900, 'stock' => 10]));
        self::assertSame(201, $this->client->getResponse()->getStatusCode());

        [$r, $b] = $this->get('/api/products');
        self::assertSame('MISS', $r->headers->get('X-Cache'), 'write must invalidate the cached list');
        self::assertSame(3, $b['count']);
    }

    public function testPriceUpdateInvalidatesItemCache(): void
    {
        [, $list] = $this->get('/api/products');
        $id = $list['data'][0]['id'];
        [$r1] = $this->get('/api/products/'.$id);
        self::assertSame('MISS', $r1->headers->get('X-Cache'));
        [$r2] = $this->get('/api/products/'.$id);
        self::assertSame('HIT', $r2->headers->get('X-Cache'));

        $this->client->request('PATCH', '/api/products/'.$id, [], [], ['CONTENT_TYPE' => 'application/json'],
            json_encode(['priceCents' => 29900]));
        self::assertSame(200, $this->client->getResponse()->getStatusCode());

        [$r3, $b3] = $this->get('/api/products/'.$id);
        self::assertSame('MISS', $r3->headers->get('X-Cache'));
        self::assertSame(29900, $b3['data']['priceCents'], 'no stale price after update');
    }

    public function testManualInvalidationEndpoint(): void
    {
        $this->get('/api/products');
        $this->client->request('POST', '/api/cache/invalidate');
        self::assertSame(200, $this->client->getResponse()->getStatusCode());
        [$r] = $this->get('/api/products');
        self::assertSame('MISS', $r->headers->get('X-Cache'));
    }

    public function testStatsCountHitsAndMisses(): void
    {
        $this->get('/api/products');
        $this->get('/api/products');
        $this->get('/api/products');
        [, $stats] = $this->get('/api/stats');
        self::assertSame(1, $stats['misses']);
        self::assertSame(2, $stats['hits']);
        self::assertSame(60, $stats['ttlSeconds']);
        self::assertSame(5, $stats['rateLimitPerMinute']);
    }

    public function testRateLimitHeadersDecrease(): void
    {
        [$r1] = $this->get('/api/products', ['HTTP_X_API_KEY' => 'client-a']);
        self::assertSame('5', $r1->headers->get('X-RateLimit-Limit'));
        self::assertSame('4', $r1->headers->get('X-RateLimit-Remaining'));
        self::assertNotNull($r1->headers->get('X-RateLimit-Reset'));

        [$r2] = $this->get('/api/products', ['HTTP_X_API_KEY' => 'client-a']);
        self::assertSame('3', $r2->headers->get('X-RateLimit-Remaining'));
    }

    public function testRateLimitReturns429WithRetryAfter(): void
    {
        for ($i = 0; $i < 5; $i++) {
            [$r] = $this->get('/api/products', ['HTTP_X_API_KEY' => 'burst-client']);
            self::assertSame(200, $r->getStatusCode());
        }
        [$r, $b] = $this->get('/api/products', ['HTTP_X_API_KEY' => 'burst-client']);
        self::assertSame(429, $r->getStatusCode());
        self::assertSame('rate_limit_exceeded', $b['error']);
        self::assertGreaterThan(0, (int) $r->headers->get('Retry-After'));
        self::assertSame('0', $r->headers->get('X-RateLimit-Remaining'));
    }

    public function testRateLimitIsPerClient(): void
    {
        for ($i = 0; $i < 6; $i++) { $this->get('/api/products', ['HTTP_X_API_KEY' => 'noisy']); }
        self::assertSame(429, $this->client->getResponse()->getStatusCode());

        [$r] = $this->get('/api/products', ['HTTP_X_API_KEY' => 'quiet']);
        self::assertSame(200, $r->getStatusCode(), 'another API key keeps its own budget');
        self::assertSame('4', $r->headers->get('X-RateLimit-Remaining'));
    }

    public function testValidationAndNotFound(): void
    {
        $this->client->request('POST', '/api/products', [], [], ['CONTENT_TYPE' => 'application/json'],
            json_encode(['sku' => 'X-1']));
        self::assertSame(422, $this->client->getResponse()->getStatusCode());

        [$r] = $this->get('/api/products/9999');
        self::assertSame(404, $r->getStatusCode());
    }

    public function testDuplicateSkuReturns409(): void
    {
        $this->client->request('POST', '/api/products', [], [], ['CONTENT_TYPE' => 'application/json'],
            json_encode(['sku' => 'KB-001', 'name' => 'Copy', 'category' => 'peripherals', 'priceCents' => 100]));
        self::assertSame(409, $this->client->getResponse()->getStatusCode());
    }
}
