<?php

declare(strict_types=1);

namespace Survos\FolioBundle\Set;

/** Item predicates, independent of the criteria that select whole folios. */
final readonly class ItemCriteria
{
    /**
     * @param list<string>                $tags  any exact, case-sensitive item tag; empty means unrestricted
     * @param ?string                     $query Elasticsearch query_string over label, description and body
     *                                           (e.g. "Rappahannock" or "county:Rappahannock"); null means unrestricted.
     * @param array<string, list<string>> $attrs Exact values per item attribute (attrs.<field>): every field must match
     *                                           one of its values, e.g. ['county' => ['Rappahannock']].
     *
     * query and attrs are Elasticsearch filters only: the SQLite document stream does not apply them.
     */
    public function __construct(public int $minImages = 0, public array $tags = [], public ?string $query = null, public array $attrs = [])
    {
        if ($minImages < 0) {
            throw new \InvalidArgumentException('minImages must be non-negative.');
        }
        if (!array_is_list($tags) || array_any($tags, static fn (mixed $tag): bool => !is_string($tag) || '' === trim($tag))) {
            throw new \InvalidArgumentException('tags must be a list of non-empty strings.');
        }
        if (null !== $query && '' === trim($query)) {
            throw new \InvalidArgumentException('query must be null or a non-empty string.');
        }
        foreach ($attrs as $field => $values) {
            if (!is_string($field) || 1 !== preg_match('/^[A-Za-z][\w.]*$/', $field) || !is_array($values) || [] === $values || !array_is_list($values)
                || array_any($values, static fn (mixed $v): bool => !is_scalar($v) || '' === trim((string) $v))) {
                throw new \InvalidArgumentException('attrs must map attribute names to non-empty lists of values.');
            }
        }
    }

    /** Filters belong in bool.filter so hits, totals and aggregations share the same scope.
     * @return list<array<string,mixed>>
     */
    public function elasticFilters(): array
    {
        $filters = [];
        if ($this->minImages > 0) {
            $filters[] = ['range' => ['imageCount' => ['gte' => $this->minImages]]];
        }
        if ([] !== $this->tags) {
            $filters[] = ['terms' => ['attrs.tags' => $this->tags]];
        }
        if (null !== $this->query) {
            $filters[] = ['query_string' => ['query' => $this->query, 'fields' => ['label', 'description', 'body'], 'default_operator' => 'AND']];
        }
        foreach ($this->attrs as $field => $values) {
            $filters[] = ['terms' => ['attrs.'.$field => array_map('strval', $values)]];
        }

        return $filters;
    }

    /** @param list<string> $itemTags */
    public function matchesTags(array $itemTags): bool
    {
        return [] === $this->tags || array_any($this->tags, static fn (string $tag): bool => in_array($tag, $itemTags, true));
    }
}
