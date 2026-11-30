<?php

declare(strict_types=1);

namespace Survos\FolioBundle\Tests\Corpus;

use PHPUnit\Framework\TestCase;
use Survos\FolioBundle\Corpus\FolioArticleQueries;

final class FolioArticleQueriesTest extends TestCase
{
    private \PDO $db;

    protected function setUp(): void
    {
        if (!in_array('duckdb', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO DuckDB required.');
        }
        $this->db = new \PDO('duckdb::memory:');
        $this->db->exec('CREATE TABLE item(core_id VARCHAR, local_id VARCHAR, label VARCHAR, dto_data VARIANT)');
        $q = $this->db->prepare('INSERT INTO item VALUES (?,?,?,?::JSON::VARIANT)');
        foreach ([['p:doc', 'i1', 'Issue', []], ['p:doc', 'i2', 'Issue', []], ['p:article', 'a1', 'Corner Store', ['issueId' => 'i1', 'date' => '2010-01-28', 'recordKind' => 'article', 'ocrText' => 'A new business']], ['p:article', 'a2', 'Ad', ['issueId' => 'i1', 'date' => '2010-01-28', 'recordKind' => 'advertisement', 'ocrText' => 'business offer']], ['p:article', 'a3', 'Fragment', ['issueId' => 'i2', 'date' => '2010-02-04', 'recordKind' => 'incomplete', 'ocrText' => 'business']], ['other:article', 'a4', 'Other paper', ['issueId' => 'i1', 'recordKind' => 'article', 'ocrText' => 'business']]] as $r) {
            $r[3] = json_encode($r[3]);
            $q->execute($r);
        }
    }

    public function testScopeAndKinds(): void
    {
        $q = new FolioArticleQueries();
        self::assertSame(['a1'], array_column($q->records($this->db, 'p', null, 'business', null, 10, false, false), 'id'));
        self::assertCount(3, $q->records($this->db, 'p', null, 'business', null, 10, true, true));
        self::assertCount(2, $q->records($this->db, 'p', 'i1', 'business', null, 10, true, true));
        self::assertSame([], $q->records($this->db, 'p', 'i2', null, 'a1', 1, true, true));
        self::assertSame([], $q->records($this->db, 'p', null, "' OR 1=1 --", null, 10, true, true));
        self::assertSame(2, $q->coverage($this->db, 'p', null)['issues']);
        self::assertSame(1, $q->coverage($this->db, 'p', 'i1')['issues']);
        self::assertSame(0, $q->coverage($this->db, 'p', 'missing')['issues']);
    }

    public function testEmbeddingManifestIsStableAndPreservesSource(): void
    {
        if (!class_exists(\Survos\AiEmbedBundle\EmbeddingService::class)) {
            self::markTestSkipped('Optional ai-embed-bundle required.');
        }
        $dir = sys_get_temp_dir().'/folio-manifest-'.bin2hex(random_bytes(6));
        $cache = new \Survos\AiEmbedBundle\DuckDbEmbeddingCache($dir.'/cache.duckdb');
        $http = new \Symfony\Component\HttpClient\MockHttpClient();
        $profile = new \Survos\AiEmbedBundle\EmbeddingProfile('gemini-embedding-2', 'test', 3, \Survos\AiEmbedBundle\GeminiEmbeddingProvider::DOCUMENT_PREFIX, \Survos\AiEmbedBundle\GeminiEmbeddingProvider::QUERY_PREFIX, 'gemini');
        $service = new \Survos\AiEmbedBundle\EmbeddingService($cache, $profile, new \Survos\AiEmbedBundle\GeminiEmbeddingProvider($http, 'unused'));
        try {
            $builder = new \Survos\FolioBundle\Corpus\FolioArticleEmbeddingManifest();
            $first = $builder->prepare($this->db, 'p', str_repeat('a', 64), $service);
            self::assertSame(['a1'], array_column($first['documents'], 'id'));
            self::assertSame($first, $builder->prepare($this->db, 'p', str_repeat('a', 64), $service));
            self::assertSame(6, (int) $this->db->query('SELECT count(*) FROM item')->fetchColumn());
            self::assertSame(0, $http->getRequestsCount());
        } finally {
            $cache->close();
            (new \Symfony\Component\Filesystem\Filesystem())->remove($dir);
        }
    }

    public function testLimitIsBounded(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new FolioArticleQueries())->records($this->db,'p',null,'x',null,1000,true,true);
    }
}
