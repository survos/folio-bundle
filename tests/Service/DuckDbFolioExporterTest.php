<?php

declare(strict_types=1);

namespace Survos\FolioBundle\Tests\Service;

use PHPUnit\Framework\TestCase;
use Survos\FolioBundle\Service\DuckDbCompanion;
use Survos\FolioBundle\Service\DuckDbFolioComparator;
use Survos\FolioBundle\Service\DuckDbFolioExporter;
use Symfony\Component\Filesystem\Filesystem;

final class DuckDbFolioExporterTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!in_array('duckdb', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Native DuckDB is required.');
        }
        $this->dir = sys_get_temp_dir().'/folio-export-'.bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->dir);
        $db = new \PDO('sqlite:'.$this->dir.'/fixture.folio');
        $db->exec("CREATE TABLE _folio_build (build_id TEXT, schema_version INTEGER); INSERT INTO _folio_build VALUES ('build-a', 1)");
        $db->exec('CREATE TABLE item (id TEXT PRIMARY KEY, core_id TEXT, local_id TEXT, dto_type TEXT, dto_data TEXT, extras TEXT, sort_key INTEGER GENERATED ALWAYS AS (json_extract(dto_data, \'$.year\')) VIRTUAL)');
        $db->prepare('INSERT INTO item(id,core_id,local_id,dto_type,dto_data,extras) VALUES (?, ?, ?, ?, ?, ?)')->execute([
            'fixture:obj:001', 'fixture:obj', '001', 'painting', json_encode(['id' => '001', 'title' => '雪', 'year' => 1900, 'hasImages' => false, 'aiTasks' => ['observe'], 'dimensions' => [['height' => 12.5]], 'description' => null], JSON_THROW_ON_ERROR), '{"custom":"retained"}',
        ]);
        $db->exec('CREATE TABLE page (id TEXT PRIMARY KEY, width INTEGER, text TEXT)');
        $db->exec("INSERT INTO page VALUES ('p1', NULL, '')");
        $db->exec('CREATE TABLE empty_table (value TEXT)');
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) {
            (new Filesystem())->remove($this->dir);
        }
    }

    public function testDeclaredSchemaContentAndMatchingCompanion(): void
    {
        $result = (new DuckDbFolioExporter())->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
        self::assertSame('build-a', $result['buildId']);
        $db = (new DuckDbCompanion($result['path'], 'build-a', 1))->open();
        self::assertSame('BIGINT', $db->query('SELECT typeof(year) FROM dto.painting')->fetchColumn());
        self::assertSame('VARCHAR[]', $db->query('SELECT typeof("aiTasks") FROM dto.painting')->fetchColumn());
        self::assertNull($db->query('SELECT "meritOverall" FROM dto.painting')->fetchColumn());
        self::assertSame(1900, $db->query('SELECT sort_key FROM item')->fetchColumn());
        self::assertSame('VARIANT/VARIANT', $db->query("SELECT typeof(dto_data) || '/' || typeof(extras) FROM item")->fetchColumn());
        self::assertSame('雪', $db->query('SELECT CAST(dto_data.title AS VARCHAR) FROM item')->fetchColumn());
        $comparison = (new DuckDbFolioComparator())->compare($this->dir.'/fixture.folio', $result['path']);
        self::assertTrue($comparison['matched']);
        self::assertSame(['painting' => 1], $comparison['dtoProjections']);
        $this->expectException(\PDOException::class);
        $db->exec('DELETE FROM item');
    }

    public function testMultipleJsonBatchesPreserveTextAndExplicitNulls(): void
    {
        $source = new \PDO('sqlite:'.$this->dir.'/fixture.folio');
        $insert = $source->prepare('INSERT INTO item(id,core_id,local_id,dto_type,dto_data,extras) VALUES (?, ?, ?, ?, ?, ?)');
        $source->beginTransaction();
        for ($i = 0; $i < 300; ++$i) {
            $id = 'batch-'.$i;
            $insert->execute(['fixture:obj:'.$id, 'fixture:obj', $id, 'painting', json_encode([
                'id' => $id, 'title' => $id, 'description' => str_repeat('Retained text '.$i.' ', 6000),
                'year' => null, 'aiTasks' => ['observe'],
            ], JSON_THROW_ON_ERROR), '{}']);
        }
        $source->commit();
        $source = null;
        $previousStorage = getenv('DUCKDB_DOCUMENT_STORAGE');
        putenv('DUCKDB_DOCUMENT_STORAGE=JSON');
        $previous = getenv('DUCKDB_MEMORY_LIMIT');
        putenv('DUCKDB_MEMORY_LIMIT=1GB');
        try {
            $result = (new DuckDbFolioExporter())->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
            self::assertSame(301, $result['counts']['dto.painting']);
            self::assertTrue((new DuckDbFolioComparator())->compare($this->dir.'/fixture.folio', $result['path'])['matched']);
            $db = (new DuckDbCompanion($result['path'], 'build-a', 1))->open();
            self::assertSame('JSON', $db->query('SELECT typeof(dto_data) FROM _item_storage LIMIT 1')->fetchColumn());
            self::assertSame(300, (int) $db->query('SELECT count(*) FROM dto.painting WHERE year IS NULL')->fetchColumn());
            self::assertSame(str_repeat('Retained text 299 ', 6000), $db->query("SELECT description FROM dto.painting WHERE title = 'batch-299'")->fetchColumn());
        } finally {
            putenv(false === $previousStorage ? 'DUCKDB_DOCUMENT_STORAGE' : 'DUCKDB_DOCUMENT_STORAGE='.$previousStorage);
            putenv(false === $previous ? 'DUCKDB_MEMORY_LIMIT' : 'DUCKDB_MEMORY_LIMIT='.$previous);
        }
    }

    public function testTypedSegmentsAndTextRoundTripWithoutVariantDuplication(): void
    {
        $segments = [
            ['id' => 's1', 'kind' => 'paragraph', 'order' => 0, 'text' => "Long text 雪\nnext line", 'anchors' => [['page' => 0, 'sourceBlockId' => 'b1', 'box' => [1, 2, 3, 4]]], 'captions' => []],
            ['id' => 's2', 'kind' => 'headline', 'order' => 1, 'text' => null, 'confidence' => null, 'anchors' => []],
        ];
        $data = ['id' => 'story', 'title' => 'Headline', 'ocrText' => str_repeat('Full body ', 1000), 'segments' => $segments, 'customMetadata' => ['reviewed' => false]];
        $source = new \PDO('sqlite:'.$this->dir.'/fixture.folio');
        $source->prepare('INSERT INTO item(id,core_id,local_id,dto_type,dto_data) VALUES (?,?,?,?,?)')->execute(['fixture:article:story', 'fixture:article', 'story', 'document', json_encode($data, JSON_THROW_ON_ERROR)]);
        $source = null;
        $result = (new DuckDbFolioExporter())->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
        $db = (new DuckDbCompanion($result['path'], 'build-a', 1))->open();
        $stored = json_decode($db->query("SELECT dto_data::JSON::VARCHAR FROM _item_storage WHERE local_id='story'")->fetchColumn(), true);
        self::assertArrayNotHasKey('segments', $stored);
        self::assertArrayNotHasKey('ocrText', $stored);
        self::assertArrayNotHasKey('title', $stored);
        self::assertSame(['reviewed' => false], $stored['customMetadata']);
        self::assertSame('VARCHAR', $db->query("SELECT typeof(_segments[1].text) FROM _item_storage WHERE local_id='story'")->fetchColumn());
        self::assertSame('MAP(VARCHAR, VARCHAR)', $db->query('SELECT typeof(_text_values) FROM _item_storage LIMIT 1')->fetchColumn());
        $restored = json_decode($db->query("SELECT dto_data::JSON::VARCHAR FROM item WHERE local_id='story'")->fetchColumn(), true);
        self::assertEquals($data, $restored);
        self::assertTrue((new DuckDbFolioComparator())->compare($this->dir.'/fixture.folio', $result['path'])['matched']);
    }

    public function testADocumentKeyedByDataIsStoredWithoutShreddingAndRoundTrips(): void
    {
        // A page layout keyed by block id: each key is a value, so VARIANT would shred it into one sub-column per block.
        $slots = [];
        for ($i = 1; $i <= DuckDbFolioExporter::MAX_SHREDDED_PATHS + 500; ++$i) {
            $slots['TB'.$i] = ['column' => $i % 7, 'span' => 1];
        }
        $data = ['id' => '002', 'year' => 1851, 'analysis' => ['slots' => $slots]];
        $source = new \PDO('sqlite:'.$this->dir.'/fixture.folio');
        $source->prepare('INSERT INTO item(id,core_id,local_id,dto_type,dto_data) VALUES (?,?,?,?,?)')->execute(['fixture:obj:002', 'fixture:obj', '002', 'painting', json_encode($data, JSON_THROW_ON_ERROR)]);
        $source = null;
        $result = (new DuckDbFolioExporter())->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
        $db = (new DuckDbCompanion($result['path'], 'build-a', 1))->open();
        self::assertSame('VARIANT', $db->query("SELECT typeof(dto_data) FROM _item_storage WHERE local_id = '002'")->fetchColumn());
        $restored = json_decode($db->query("SELECT dto_data::JSON::VARCHAR FROM item WHERE local_id = '002'")->fetchColumn(), true);
        self::assertEquals($slots, $restored['analysis']['slots']);
        self::assertTrue((new DuckDbFolioComparator())->compare($this->dir.'/fixture.folio', $result['path'])['matched']);
    }

    public function testVariantPathsCountsLeavesAcrossDocuments(): void
    {
        $db = new \PDO('duckdb::memory:');
        $db->exec("CREATE TABLE item (dto_data VARCHAR); INSERT INTO item VALUES ('{\"a\":1,\"b\":{\"c\":2}}'), ('{\"a\":3,\"d\":[1,2]}'), (NULL)");
        self::assertSame(3, DuckDbFolioExporter::variantPaths($db, 'dto_data'));
    }

    public function testInvalidDocumentStorageLeavesPublishedFileUntouched(): void
    {
        $previous = getenv('DUCKDB_DOCUMENT_STORAGE');
        file_put_contents($this->dir.'/fixture.dfolio', 'previous snapshot');
        putenv('DUCKDB_DOCUMENT_STORAGE=invalid');
        try {
            try {
                (new DuckDbFolioExporter())->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
                self::fail('Invalid storage must fail before exporting.');
            } catch (\InvalidArgumentException $error) {
                self::assertStringContainsString('DUCKDB_DOCUMENT_STORAGE', $error->getMessage());
                self::assertSame('previous snapshot', file_get_contents($this->dir.'/fixture.dfolio'));
                self::assertSame([], glob($this->dir.'/.dfolio-export-*') ?: []);
            }
        } finally {
            putenv(false === $previous ? 'DUCKDB_DOCUMENT_STORAGE' : 'DUCKDB_DOCUMENT_STORAGE='.$previous);
        }
    }

    public function testItemHasAUniqueIdentityIndexAndPagesAreIndexedByRow(): void
    {
        $source = new \PDO('sqlite:'.$this->dir.'/fixture.folio');
        $source->exec("ALTER TABLE page ADD COLUMN row_id TEXT; UPDATE page SET row_id = 'fixture:obj:001'");
        $source = null;
        $result = (new DuckDbFolioExporter())->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
        $db = (new DuckDbCompanion($result['path'], 'build-a', 1))->open();
        self::assertSame('[id]', $db->query("SELECT expressions::VARCHAR FROM duckdb_indexes() WHERE table_name = '_item_storage' AND is_unique")->fetchColumn());
        self::assertSame(1, (int) $db->query("SELECT count(*) FROM duckdb_indexes() WHERE table_name = 'page' AND expressions::VARCHAR = '[row_id]'")->fetchColumn());
        self::assertSame('p1', $db->query("SELECT id FROM page WHERE row_id = 'fixture:obj:001'")->fetchColumn());
        self::assertTrue((new DuckDbFolioComparator())->compare($this->dir.'/fixture.folio', $result['path'])['matched']);
    }

    public function testPagesAreOnTheItemAndImageFieldsThatRepeatAPageAreRemoved(): void
    {
        $source = new \PDO('sqlite:'.$this->dir.'/fixture.folio');
        $source->exec('ALTER TABLE page ADD COLUMN row_id TEXT; ALTER TABLE page ADD COLUMN seq INTEGER; ALTER TABLE page ADD COLUMN url TEXT; ALTER TABLE page ADD COLUMN source_url TEXT');
        $source->exec("UPDATE page SET row_id = 'fixture:obj:001', seq = 2, url = 's3://bucket/orig/back.jpg', source_url = 'https://museum.example/back.jpg'");
        $source->exec("INSERT INTO page (id, row_id, seq, url, source_url) VALUES ('p0', 'fixture:obj:001', 1, 's3://bucket/orig/front.jpg', 'https://museum.example/front.jpg')");
        // thumbnailUrl is the archived first page, largeImageUrl its source: both repeat the page. iiifBase is its own service.
        $source->exec("UPDATE item SET dto_data = json_set(dto_data, '$.thumbnailUrl', 'https://storage.example/bucket/orig/front.jpg', '$.largeImageUrl', 'https://museum.example/front.jpg', '$.iiifBase', 'https://iiif.example/front')");
        $source = null;
        $result = (new DuckDbFolioExporter())->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
        $db = (new DuckDbCompanion($result['path'], 'build-a', 1))->open();
        self::assertSame(['p0', 'p1'], json_decode($db->query('SELECT CAST(to_json(list_transform(pages, lambda p: p.id)) AS VARCHAR) FROM item')->fetchColumn(), true));
        self::assertSame('s3://bucket/orig/front.jpg', $db->query('SELECT pages[1].url FROM item')->fetchColumn());
        $data = json_decode($db->query('SELECT CAST(CAST(dto_data AS JSON) AS VARCHAR) FROM item')->fetchColumn(), true);
        self::assertArrayNotHasKey('thumbnailUrl', $data);
        self::assertArrayNotHasKey('largeImageUrl', $data);
        self::assertSame('https://iiif.example/front', $data['iiifBase']);
        self::assertSame('雪', $data['title']);
        self::assertNull($db->query('SELECT "thumbnailUrl" FROM dto.painting')->fetchColumn());
        self::assertTrue((new DuckDbFolioComparator())->compare($this->dir.'/fixture.folio', $result['path'])['matched']);
    }

    public function testTheFinishedDfolioIsPackedWithABlockSizeForItsSize(): void
    {
        self::assertSame(16384, DuckDbFolioExporter::blockSize(1024 * 1024));
        self::assertSame(16384, DuckDbFolioExporter::blockSize(DuckDbFolioExporter::SMALL_DFOLIO_BYTES - 1));
        self::assertSame(65536, DuckDbFolioExporter::blockSize(DuckDbFolioExporter::SMALL_DFOLIO_BYTES));
        $result = (new DuckDbFolioExporter())->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
        $db = (new DuckDbCompanion($result['path'], 'build-a', 1))->open();
        self::assertSame(16384, (int) $db->query('SELECT block_size FROM pragma_database_size()')->fetchColumn());
    }

    public function testMemoryLimitEnvIsValidatedAndLeavesNoSpillBehind(): void
    {
        putenv('DUCKDB_MEMORY_LIMIT=1GB');
        try {
            $result = (new DuckDbFolioExporter())->export($this->dir.'/fixture.folio', $this->dir.'/capped.dfolio');
            self::assertSame('build-a', $result['buildId']);
            self::assertSame([], glob($this->dir.'/.dfolio-export-*') ?: []);
            putenv('DUCKDB_MEMORY_LIMIT=1; DROP TABLE item');
            $this->expectException(\InvalidArgumentException::class);
            (new DuckDbFolioExporter())->export($this->dir.'/fixture.folio', $this->dir.'/bad.dfolio');
        } finally {
            putenv('DUCKDB_MEMORY_LIMIT');
        }
    }

    public function testStaleCompanionRejectedAndMissingCompanionOptional(): void
    {
        self::assertNull((new DuckDbCompanion($this->dir.'/absent.dfolio', 'build-a', 1))->open());
        (new DuckDbFolioExporter())->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
        $this->expectException(\RuntimeException::class);
        (new DuckDbCompanion($this->dir.'/fixture.dfolio', 'build-b', 1))->open();
    }

    public function testEncodedListProjectsWithoutChangingSourcePayload(): void
    {
        $source = new \PDO('sqlite:'.$this->dir.'/fixture.folio');
        $payload = json_encode(['id' => 123, 'aiTasks' => '["observe","analyze"]'], JSON_THROW_ON_ERROR);
        $source->prepare('UPDATE item SET dto_data = ?')->execute([$payload]);
        $source = null;
        $result = (new DuckDbFolioExporter())->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
        $db = (new DuckDbCompanion($result['path'], 'build-a', 1))->open();
        self::assertEquals(json_decode($payload, true), json_decode($db->query('SELECT CAST(CAST(dto_data AS JSON) AS VARCHAR) FROM item')->fetchColumn(), true));
        self::assertSame('["observe","analyze"]', $db->query('SELECT to_json("aiTasks")::VARCHAR FROM dto.painting')->fetchColumn());
        self::assertTrue((new DuckDbFolioComparator())->compare($this->dir.'/fixture.folio', $result['path'])['matched']);
    }

    public function testInvalidEncodedListPreservesPublishedSnapshot(): void
    {
        $exporter = new DuckDbFolioExporter();
        $exporter->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
        $hash = hash_file('sha256', $this->dir.'/fixture.dfolio');
        $source = new \PDO('sqlite:'.$this->dir.'/fixture.folio');
        $source->prepare('UPDATE item SET dto_data = ?')->execute(['{"id":"001","aiTasks":"not-json"}']);
        $source = null;
        try {
            $exporter->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
            self::fail('Malformed lists must fail, not disappear.');
        } catch (\PDOException) {
            self::assertSame($hash, hash_file('sha256', $this->dir.'/fixture.dfolio'));
        }
    }

    public function testInvalidTypedRebuildPreservesPublishedDuck(): void
    {
        $exporter = new DuckDbFolioExporter();
        $exporter->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
        $hash = hash_file('sha256', $this->dir.'/fixture.dfolio');
        $source = new \PDO('sqlite:'.$this->dir.'/fixture.folio');
        $source->prepare('UPDATE item SET dto_data = ?')->execute(['{"id":"001","year":"not-a-year"}']);
        $source = null;
        try {
            $exporter->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
            self::fail('Invalid integer must not be silently replaced by NULL.');
        } catch (\PDOException) {
            self::assertSame($hash, hash_file('sha256', $this->dir.'/fixture.dfolio'));
        }
    }

    public function testWrongValueFailsComparisonEvenWithEqualCounts(): void
    {
        (new DuckDbFolioExporter())->export($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
        $db = new \PDO('duckdb:'.$this->dir.'/fixture.dfolio');
        $db->exec("UPDATE dto.painting SET title = 'wrong'");
        $db = null;
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('DTO value mismatch');
        (new DuckDbFolioComparator())->compare($this->dir.'/fixture.folio', $this->dir.'/fixture.dfolio');
    }
}
