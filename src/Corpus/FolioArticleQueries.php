<?php

declare(strict_types=1);

namespace Survos\FolioBundle\Corpus;

use Survos\DataContracts\Vocabulary\ItemField;
use Survos\DataContracts\Vocabulary\PeriodicalVocabulary;
use Survos\FolioBundle\Entity\Core;

/** Bounded, parameterized reads; callers supply an already authorized folio connection. */
final class FolioArticleQueries
{
    public function records(\PDO $db, string $folio, ?string $issue, ?string $query, ?string $id, int $limit, bool $ads, bool $fragments): array
    {
        if ($limit < 1 || $limit > 30) {
            throw new \InvalidArgumentException('Limit must be 1–30.');
        }
        $where = ['core_id = ?'];
        $args = [Core::id($folio, PeriodicalVocabulary::ARTICLE_CORE)];
        if (null !== $issue) {
            $where[] = self::field(ItemField::ISSUE_ID).' = ?';
            $args[] = $issue;
        }
        if (null !== $id) {
            $where[] = 'local_id = ?';
            $args[] = $id;
        }
        if (null !== $query) {
            if ('' === trim($query) || mb_strlen($query) > 500) {
                throw new \InvalidArgumentException('Query must contain 1–500 characters.');
            }
            $where[] = '(contains(lower(label), lower(?)) OR contains(lower('.self::field(ItemField::OCR_TEXT).'), lower(?)))';
            $args[] = trim($query);
            $args[] = trim($query);
        }
        if (!$ads) {
            $where[] = self::field(ItemField::RECORD_KIND)." <> 'advertisement'";
        }
        if (!$fragments) {
            $where[] = self::field(ItemField::RECORD_KIND)." <> 'incomplete'";
        }
        $args[] = $limit;
        $q = $db->prepare('SELECT local_id, label, CAST(dto_data AS JSON)::VARCHAR AS data FROM item WHERE '.implode(' AND ', $where).' ORDER BY local_id LIMIT ?');
        $q->execute($args);

        return array_map(static fn (array $r): array => ['id' => $r['local_id'], 'title' => $r['label'], 'data' => json_decode($r['data'], true, flags: JSON_THROW_ON_ERROR)], $q->fetchAll(\PDO::FETCH_ASSOC));
    }

    public function coverage(\PDO $db, string $folio, ?string $issue): array
    {
        $where = 'core_id = ?';
        $args = [Core::id($folio, PeriodicalVocabulary::ARTICLE_CORE)];
        if (null !== $issue) {
            $where .= ' AND '.self::field(ItemField::ISSUE_ID).' = ?';
            $args[] = $issue;
        }
        $q = $db->prepare('SELECT '.self::field(ItemField::RECORD_KIND).' AS kind, count(*) AS records, min('.self::field(ItemField::DATE).') AS firstDate, max('.self::field(ItemField::DATE).') AS lastDate FROM item WHERE '.$where.' GROUP BY kind ORDER BY kind');
        $q->execute($args);
        $counts = $q->fetchAll(\PDO::FETCH_ASSOC);
        $q = $db->prepare('SELECT count(*) FROM item WHERE core_id = ?'.(null !== $issue ? ' AND local_id = ?' : ''));
        $q->execute(null !== $issue ? [Core::id($folio, PeriodicalVocabulary::ISSUE_CORE), $issue] : [Core::id($folio, PeriodicalVocabulary::ISSUE_CORE)]);

        return ['issues' => (int) $q->fetchColumn(), 'kinds' => $counts, 'countBasis' => 'Derived records by kind, not verified complete or deduplicated stories. Date bounds do not imply continuous coverage.'];
    }

    private static function field(string $field): string
    {
        return "json_extract_string(CAST(dto_data AS JSON), '$.".$field."')";
    }
}
