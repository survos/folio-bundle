<?php

declare(strict_types=1);

namespace Survos\FolioBundle\Service;

/** Physical types for known document text and ordered segments; item remains the read interface. */
final class DuckDbDocumentStorage
{
    public static function shape(): array
    {
        return [
            '_text_values' => 'MAP(VARCHAR, VARCHAR)',
            '_segments_present' => 'BOOLEAN',
            '_segments' => [[
                '_present' => ['VARCHAR'], 'id' => 'VARCHAR', 'kind' => 'VARCHAR', 'order' => 'BIGINT',
                'text' => 'VARCHAR', 'confidence' => 'DOUBLE', 'captions' => ['JSON'],
                'anchors' => [[
                    '_present' => ['VARCHAR'], 'page' => 'BIGINT', 'box' => ['DOUBLE'],
                    'printed' => 'VARCHAR', 'sourceBlockId' => 'VARCHAR', 'field' => 'VARCHAR',
                    'from' => 'BIGINT', 'to' => 'BIGINT',
                ]],
            ]],
        ];
    }

    public static function prepare(array $row, array $contract): array
    {
        $data = json_decode($row['dto_data'], true, flags: JSON_THROW_ON_ERROR);
        $texts = [];
        foreach ($contract as $field => $type) {
            if ('VARCHAR' === $type && isset($data[$field]) && is_string($data[$field])) {
                $texts[$field] = $data[$field];
            }
        }
        if (isset($data['segments']) && (!is_array($data['segments']) || !array_is_list($data['segments']))) {
            throw new \UnexpectedValueException('Segments must be an ordered list.');
        }
        $present = isset($data['segments']);
        $segments = null;
        if ($present) {
            $segments = [];
            foreach ($data['segments'] as $segment) {
                $segment = self::pad($segment, self::shape()['_segments'][0]);
                if (null !== $segment['anchors']) {
                    $segment['anchors'] = array_map(static fn (array $a): array => self::pad($a, self::shape()['_segments'][0]['anchors'][0]), $segment['anchors']);
                }
                $segments[] = $segment;
            }
        }

        if ($present) {
            unset($data['segments']);
            $row['dto_data'] = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $row + ['_text_values' => (object) $texts, '_segments_present' => $present, '_segments' => $segments];
    }

    private static function pad(array $value, array $shape): array
    {
        if (array_diff(array_keys($value), array_keys($shape)) || array_key_exists('_present', $value)) {
            throw new \UnexpectedValueException('Segment contains fields outside the typed segment contract.');
        }

        return ['_present' => array_keys($value)] + $value + array_fill_keys(array_keys($shape), null);
    }

    /** Remove only values preserved in typed columns, then expose a lossless legacy document view. */
    public static function finish(\PDO $db): void
    {
        // UPDATE may relocate DuckDB rowids. Keep immutable item identities for every batch.
        $db->exec('CREATE TEMP TABLE _storage_ids AS SELECT id, floor(sum(length(dto_data)) OVER (ORDER BY id) / 1048576) AS bucket FROM item');
        $batches = $db->query('SELECT DISTINCT bucket FROM _storage_ids ORDER BY bucket')->fetchAll(\PDO::FETCH_COLUMN);
        foreach ($batches as $bucket) {
            $db->exec('CREATE TEMP TABLE _storage_batch AS SELECT i.id, i.dto_data, i._text_values, i._segments_present FROM item i JOIN _storage_ids b ON b.id = i.id WHERE b.bucket = '.(int) $bucket);
            $db->exec("UPDATE _storage_batch SET _text_values = map_from_entries(list_filter(map_entries(_text_values), lambda e: json_exists(dto_data, '/' || e.key)))");
            $db->exec("UPDATE _storage_batch SET dto_data = json_merge_patch(dto_data::JSON,
                to_json(map(map_keys(_text_values), list_transform(map_keys(_text_values), lambda k: NULL::VARCHAR))),
                CASE WHEN _segments_present THEN '{\"segments\":null}'::JSON ELSE '{}'::JSON END)::VARCHAR");
            $db->exec('UPDATE item SET dto_data = b.dto_data, _text_values = b._text_values FROM _storage_batch b WHERE item.id = b.id');
            $db->exec('DROP TABLE _storage_batch');
        }
        $db->exec('DROP TABLE _storage_ids');
    }

    public static function expose(\PDO $db): void
    {
        // Select exactly the original keys, including explicit nulls. Nested structs otherwise serialize absent fields as null.
        $anchor = self::selectKeys('to_json(a)', 'a._present');
        $segment = self::selectKeys("json_merge_patch(to_json(s), json_object('anchors', CASE WHEN s.anchors IS NULL THEN NULL ELSE to_json(list_transform(s.anchors, lambda a: $anchor)) END))", 's._present');
        $db->exec('ALTER TABLE item RENAME TO _item_storage');
        $db->exec("CREATE VIEW item AS SELECT * EXCLUDE (dto_data, _text_values, _segments_present, _segments),
            CAST(json_merge_patch(dto_data::JSON, to_json(_text_values),
                CASE WHEN _segments_present THEN json_object('segments', list_transform(_segments, lambda s: $segment)) ELSE '{}'::JSON END) AS VARIANT) AS dto_data
            FROM _item_storage");
    }

    private static function selectKeys(string $json, string $keys): string
    {
        return "to_json(map($keys, list_transform($keys, lambda k: json_extract($json, '/' || k))))";
    }
}
