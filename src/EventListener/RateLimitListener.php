<?php
namespace App\EventListener;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\RateLimiter\RateLimiterFactory;
/**
 * Per-client fixed-window rate limit on the catalog endpoints.
 * Client identity is the X-Api-Key header when present, else the client IP.
 * Every response carries X-RateLimit-* headers; over the limit the API
 * answers 429 with Retry-After instead of doing the work.
 */
final class RateLimitListener
{
    public function __construct(private RateLimiterFactory $apiLimiter) {}
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 10)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !str_starts_with($event->getRequest()->getPathInfo(), '/api/products')) { return; }
        $request = $event->getRequest();
        $key = $request->headers->get('X-Api-Key') ?: ($request->getClientIp() ?? 'unknown');
        $limit = $this->apiLimiter->create($key)->consume(1);
        $request->attributes->set('_rate_limit', $limit);
        if (!$limit->isAccepted()) {
            $retryAfter = max(1, $limit->getRetryAfter()->getTimestamp() - time());
            $event->setResponse(new JsonResponse(
                ['error' => 'rate_limit_exceeded', 'message' => 'Too many requests. Retry after '.$retryAfter.'s.'],
                429,
                ['Retry-After' => (string) $retryAfter],
            ));
        }
    }
    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function onResponse(ResponseEvent $event): void
    {
        $limit = $event->getRequest()->attributes->get('_rate_limit');
        if (!$limit) { return; }
        $headers = $event->getResponse()->headers;
        $headers->set('X-RateLimit-Limit', (string) $limit->getLimit());
        $headers->set('X-RateLimit-Remaining', (string) $limit->getRemainingTokens());
        $headers->set('X-RateLimit-Reset', (string) $limit->getRetryAfter()->getTimestamp());
    }
}
