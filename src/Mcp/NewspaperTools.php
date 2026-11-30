<?php

declare(strict_types=1);

namespace Survos\FolioBundle\Mcp;

use Mcp\Capability\Attribute\McpTool;
use Mcp\Schema\ToolAnnotations;
use Survos\FolioBundle\Corpus\ArticleCorpusInterface;

/** Transport only: an ES adapter can implement the same corpus contract. */
final readonly class NewspaperTools
{
    public function __construct(private ArticleCorpusInterface $corpus,
        private string $defaultPublication = '')
    {
    }

    /** List the publication codes available on this endpoint and their supported retrieval modes. */
    #[McpTool(name: 'list_publications', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
    public function publications(): array
    {
        return $this->corpus->publications();
    }

    /** Exact issue and derived-record counts by kind. Date bounds are not proof of continuous coverage. */
    #[McpTool(name: 'archive_coverage', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
    public function coverage(?string $publication = null, ?string $issue = null): array
    {
        return $this->call(fn () => $this->corpus->coverage($publication ?? $this->defaultPublication, $issue));
    }

    /** Search article text. Use mode semantic for questions when advertised, or lexical for exact phrases. Results report their mode. Ads and unresolved fragments are opt-in. */
    #[McpTool(name: 'find_articles', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
    public function find(string $query, ?string $publication = null, ?string $issue = null, int $limit = 10, bool $includeAds = false, bool $includeFragments = false, string $mode = 'lexical'): array
    {
        return $this->call(fn () => $this->corpus->search($publication ?? $this->defaultPublication, $query, $issue, $limit, $includeAds, $includeFragments, $mode));
    }

    /** Read a search result's source text and reader URL. IDs belong to a publication and build revision; preserve those alongside citations. */
    #[McpTool(name: 'get_article', annotations: new ToolAnnotations(readOnlyHint: true, openWorldHint: false))]
    public function get(string $id, ?string $publication = null, ?string $issue = null): array
    {
        return $this->call(fn () => $this->corpus->article($publication ?? $this->defaultPublication, $id, $issue));
    }

    private function call(\Closure $operation): array
    {
        try {
            return $operation();
        } catch (\InvalidArgumentException $e) {
            throw new \Mcp\Exception\ToolCallException($e->getMessage(), previous: $e);
        }
    }
}
