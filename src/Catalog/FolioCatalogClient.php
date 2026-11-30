<?php

declare(strict_types=1);

namespace Survos\FolioBundle\Catalog;

use Psr\Log\LoggerInterface;
use Survos\FolioBundle\Event\FolioPublicationChangedEvent;
use Survos\FolioBundle\Set\FolioSetResolver;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The one client for the hub's folio catalog.
 *
 * zm publishes which folios exist and what they are. Reading that had been written three times —
 * ink's FolioCatalog (/folio/list.json), fotostory's FolioCatalogClient (/api/dataset_infos, moved
 * there in 2026-07 after list.json answered 0 for a provider with 17 built folios), and mastheads'
 * InkCatalog (ink's own /folios.json) — three endpoints, three cache policies, three opinions on
 * what a missing field means. Consumers ask this instead.
 *
 * Two behaviours are deliberate, both inherited from ink's version because it got them right:
 *
 *  - An outage is not an empty catalog. A failed fetch keeps the last good payload and marks the
 *    result stale; callers that would otherwise "resolve" a folio set to nothing, and unpublish a
 *    site's entire contents on a blip, can check {@see isStale()} first.
 *  - The response shape is tolerated, not trusted. Deployments serve both a bare array and
 *    {"folios": [...]} today; an entry missing its datasetKey is skipped, not faked.
 *
 * Transport is an implementation detail on purpose. It reads /folio/list.json, which is the only
 * endpoint carrying the archive fields folio:pull needs (downloadUrl, checksum, compressed) and
 * now also carries tags. When that becomes a proper API Platform resource — self-documenting,
 * paginated, filterable — this class changes and its callers do not.
 */
final class FolioCatalogClient implements \Symfony\Contracts\Service\ResetInterface
{
    /** @var list<FolioCatalogEntry>|null */
    private ?array $entries = null;

    /** Last publication identities observed by THIS worker; deliberately survives reset(). */
    private ?array $observed = null;

    private bool $stale = false;

    private ?int $fetchedAt = null;

    public function reset(): void
    {
        $this->entries = null;
        $this->stale = false;
        $this->fetchedAt = null;
    }

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $server,
        private readonly string $cacheFile,
        private readonly int $ttl = 300,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?Filesystem $filesystem = null,
        private readonly ?DatasetPublicationClient $datasets = null,
        private readonly ?EventDispatcherInterface $events = null,
    ) {
    }

    public function url(): string
    {
        return null !== $this->datasets ? $this->datasets->source().'/api/datasets' : rtrim($this->server, '/').'/folio/list.json';
    }

    /** Whether the entries currently held came from cache because the hub could not be reached. */
    public function isStale(): bool
    {
        $this->all();

        return $this->stale;
    }

    /** Unix time of the payload in hand, cached or fresh; null when there has never been one. */
    public function fetchedAt(): ?int
    {
        $this->all();

        return $this->fetchedAt;
    }

    /**
     * Observe the sync workflow's last published catalog without contacting the hub.
     * Web requests must not turn an expired (or missing) catalog into a remote fetch.
     * Seeding entries also keeps subsequent all()/find() calls local for this request.
     *
     * @return list<FolioCatalogEntry>
     */
    public function readPublished(): array
    {
        $saved = $this->readCache();
        $entries = $this->cachedEntries($saved);
        $this->fetchedAt = null !== $saved ? (int) ($saved['fetchedAt'] ?? 0) ?: null : null;
        $this->stale = null === $this->fetchedAt || time() - $this->fetchedAt >= $this->ttl;
        // A missing/corrupt cache is not an authoritative withdrawal. Only a valid
        // catalog, including a deliberately empty one, may invalidate publications.
        if (null !== $saved) {
            $this->observe($entries, $entries);
        }

        return $this->entries = $entries;
    }

    /**
     * Every published folio.
     *
     * @return list<FolioCatalogEntry>
     */
    public function all(): array
    {
        if (null !== $this->entries) {
            return $this->entries;
        }

        $saved = $this->readCache();
        $previousEntries = $this->cachedEntries($saved);
        $publish = false;
        $fresh = null !== $saved && (time() - (int) ($saved['fetchedAt'] ?? 0)) < $this->ttl;

        if (!$fresh) {
            try {
                $payload = null !== $this->datasets
                    ? [DatasetField::FOLIOS => $this->datasetRows($this->datasets->datasets())]
                    : $this->http->request('GET', $this->url(), [
                        // A catalog read sits in front of a page render; a hung hub must not hang the
                        // site when a cached answer is right there.
                        'timeout' => 5,
                        'max_duration' => 10,
                    ])->toArray();

                $saved = ['source' => $this->url(), 'fetchedAt' => time(), 'folios' => self::rows($payload)];
                $publish = true;
            } catch (\Throwable $e) {
                $this->stale = true;
                $this->logger?->warning('Folio catalog unavailable; keeping the last recorded metadata', [
                    'url' => $this->url(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->fetchedAt = null !== $saved ? (int) ($saved['fetchedAt'] ?? 0) ?: null : null;

        $entries = [];
        foreach (is_array($saved['folios'] ?? null) ? $saved['folios'] : [] as $row) {
            if (is_array($row) && ($entry = FolioCatalogEntry::fromArray($row)) !== null) {
                $entries[] = $entry;
            }
        }

        $this->observe($entries, $previousEntries);
        if ($publish) {
            $this->writeCache($saved);
        }

        return $this->entries = $entries;
    }

    public function find(string $datasetKey): ?FolioCatalogEntry
    {
        foreach ($this->all() as $entry) {
            if ($entry->datasetKey === $datasetKey && null === $entry->locale) {
                return $entry;
            }
        }

        return null;
    }

    public function usesDatasetApi(): bool
    {
        return null !== $this->datasets;
    }

    public function source(): string
    {
        return $this->datasets?->source() ?? rtrim($this->server, '/');
    }

    public function downloadHeaders(string $url): array
    {
        return $this->datasets?->downloadHeaders($url) ?? [];
    }

    /** Download a dataset API artifact, verified against the provider's X-Artifact-Sha256. */
    public function download(string $url, string $destination): int
    {
        if (null === $this->datasets) {
            throw new \LogicException('Verified artifact downloads require dataset_api configuration.');
        }

        return $this->datasets->download($url, $destination);
    }

    /** Strict full refresh: an outage is a failure, never a successful empty synchronization. */
    public function refresh(): array
    {
        $this->entries = null;
        $this->stale = false;
        if (null === $this->datasets) {
            $payload = $this->http->request('GET', $this->url())->toArray();
            $rows = self::rows($payload);
        } else {
            $rows = $this->datasetRows($this->datasets->datasets());
        }
        $this->publishRows($rows);

        return $this->entries;
    }

    /** SQLite artifacts for explicit archive pulls, separate from the reader catalog/cache. */
    public function sqliteEntries(): array
    {
        if (null === $this->datasets) {
            return $this->refresh();
        }
        $entries = [];
        foreach ($this->datasets->datasets() as $dataset) {
            array_push($entries, ...FolioCatalogEntry::fromSqliteDataset($dataset, $this->datasets));
        }

        return $entries;
    }

    /** Make the candidate catalog visible to the caller, but return a checkpoint only on success. */
    public function synchronize(?array $checkpoint, bool $full, callable $apply): array
    {
        if (null === $this->datasets) {
            throw new \LogicException('Incremental sync requires dataset_api configuration.');
        }
        $prepared = $this->datasets->changes($checkpoint, $full);
        $previous = $this->entries;
        $previousFetchedAt = $this->fetchedAt;
        $previousStale = $this->stale;
        $rows = $this->datasetRows($prepared[DatasetField::ITEMS]);
        $this->entries = array_map(FolioCatalogEntry::fromArray(...), $rows);
        $this->fetchedAt = time();
        $this->stale = false;
        try {
            $apply($this->entries);
            $prepared[DatasetField::LAST_SUCCESSFUL_SYNC_AT] = (new \DateTimeImmutable())->format(DATE_ATOM);
            $this->publishRows($rows);

            return $prepared;
        } catch (\Throwable $error) {
            $this->entries = $previous;
            $this->fetchedAt = $previousFetchedAt;
            $this->stale = $previousStale;
            throw $error;
        }
    }

    private function datasetRows(array $datasets): array
    {
        $rows = [];
        foreach ($datasets as $dataset) {
            foreach (FolioCatalogEntry::fromDataset($dataset, $this->datasets) as $entry) {
                $rows[] = get_object_vars($entry);
            }
        }

        return $rows;
    }

    private function publishRows(array $rows): void
    {
        $this->entries = array_map(FolioCatalogEntry::fromArray(...), $rows);
        $this->fetchedAt = time();
        $this->stale = false;
        $this->observe($this->entries, $this->cachedEntries($this->readCache()));
        $this->writeCache([DatasetField::SOURCE => $this->url(), DatasetField::FETCHED_AT => $this->fetchedAt, DatasetField::FOLIOS => $rows]);
    }

    /**
     * A scheduler only updates the shared catalog file. Every worker compares its own last
     * observed identities when it reads that file, so invalidation is not confined to the CLI.
     * A new worker starts from the on-disk catalog; it has no old handles to invalidate.
     *
     * @param list<FolioCatalogEntry> $entries
     * @param list<FolioCatalogEntry> $baseline
     */
    private function observe(array $entries, array $baseline): void
    {
        if (null === $this->observed) {
            $this->observed = [];
            foreach ($baseline as $entry) {
                $this->observed[$entry->datasetKey][$entry->artifactCode()] = $entry;
            }
        }
        $current = [];
        foreach ($entries as $entry) {
            $current[$entry->datasetKey][$entry->artifactCode()] = $entry;
        }
        foreach (array_unique([...array_keys($this->observed), ...array_keys($current)]) as $key) {
            $previous = $this->observed[$key] ?? [];
            $next = $current[$key] ?? [];
            $identity = static function (array $variants): array {
                $result = [];
                foreach ($variants as $code => $entry) {
                    $result[$code] = [$entry->revision, $entry->remoteUri, $entry->checksum, $entry->updatedAt];
                }
                ksort($result);

                return $result;
            };
            if ($identity($previous) !== $identity($next)) {
                $this->events?->dispatch(new FolioPublicationChangedEvent($key, array_values($previous), array_values($next)));
            }
        }
        // Only acknowledge once every listener succeeded; failures are retried on the next read.
        $this->observed = $current;
    }

    /** @return list<FolioCatalogEntry> */
    private function cachedEntries(?array $saved): array
    {
        if (null === $saved) {
            return [];
        }

        return array_values(array_filter(array_map(FolioCatalogEntry::fromArray(...), array_filter($saved[DatasetField::FOLIOS], 'is_array'))));
    }

    /**
     * Entries matching folio-set criteria — `tags`, `tagsAll`, `provider`, `contentType`, `minRows`.
     *
     * Evaluated by {@see FolioSetResolver::matches()}, the same function that resolves a set
     * against the local registry, so a set selects the same folios whichever side answers.
     *
     * @param array<string, mixed> $criteria
     *
     * @return list<FolioCatalogEntry>
     */
    public function matching(array $criteria): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (FolioCatalogEntry $e): bool => FolioSetResolver::matches($criteria, [
                'datasetKey' => $e->datasetKey,
                'provider' => $e->provider,
                'tags' => $e->tags,
                'contentTypes' => null !== $e->contentType ? [strtolower($e->contentType)] : [],
                'rowCount' => $e->rowCount,
            ]),
        ));
    }

    /**
     * Both shapes seen in production: a bare array of folios, and {"folios": [...]}.
     *
     * @param array<mixed> $payload
     *
     * @return list<mixed>
     */
    private static function rows(array $payload): array
    {
        if (is_array($payload['folios'] ?? null)) {
            return array_values($payload['folios']);
        }

        return array_is_list($payload) ? $payload : [];
    }

    /** @return array<string, mixed>|null */
    private function readCache(): ?array
    {
        if (!is_file($this->cacheFile)) {
            return null;
        }

        try {
            $saved = json_decode((string) file_get_contents($this->cacheFile), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Throwable $e) {
            $this->logger?->warning('Cannot read the folio catalog cache', ['error' => $e->getMessage()]);

            return null;
        }

        // A cache written against a different hub is not this hub's catalog.
        if (!is_array($saved) || ($saved['source'] ?? null) !== $this->url() || !is_array($saved['folios'] ?? null)) {
            return null;
        }

        return $saved;
    }

    /** @param array<string, mixed> $saved */
    private function writeCache(array $saved): void
    {
        try {
            ($this->filesystem ?? new Filesystem())->dumpFile($this->cacheFile, json_encode($saved, JSON_THROW_ON_ERROR));
        } catch (\Throwable $e) {
            // An unwritable cache dir costs a fetch per request, which is worth a warning and
            // nothing more — the catalog itself still answered.
            $this->logger?->warning('Cannot write the folio catalog cache', ['error' => $e->getMessage()]);
        }
    }
}
