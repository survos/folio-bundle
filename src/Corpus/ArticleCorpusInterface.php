<?php

declare(strict_types=1);

namespace Survos\FolioBundle\Corpus;

/** Publication-scoped retrieval contract; transports and storage engines stay outside it. */
interface ArticleCorpusInterface
{
    public function publications(): array;

    public function coverage(string $publication, ?string $issue = null): array;

    public function search(string $publication, string $query, ?string $issue = null, int $limit = 10, bool $includeAds = false, bool $includeFragments = false, string $mode = 'lexical'): array;

    public function article(string $publication, string $id, ?string $issue = null): array;
}
