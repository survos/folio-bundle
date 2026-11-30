<?php

declare(strict_types=1);

namespace Survos\FolioBundle\EventListener;

use Survos\FolioBundle\Catalog\FolioCatalogClient;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;

/** Observe the sync process's catalog before routes, controllers or application caches run. */
final readonly class FolioPublicationRefreshListener
{
    public function __construct(private FolioCatalogClient $catalog)
    {
    }

    #[AsEventListener(priority: 512)]
    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        // Runs before routing: use the path, not the as-yet unset route name.
        $path = $event->getRequest()->getPathInfo();
        if (preg_match('{^/_(?:wdt|profiler)(?:/|$)}', $path)) {
            return;
        }
        $this->catalog->reset();
        $this->catalog->readPublished();
    }
}
