<?php

declare(strict_types=1);

namespace Survos\FolioBundle\Tests\Service;

use PHPUnit\Framework\TestCase;
use Survos\FolioBundle\Service\DuckDbFolioExporter;

final class DuckDbPageCopiesTest extends TestCase
{
    /** A microfilm roll: hundreds of pages on one record that also carries all their text. */
    public function testAManyPageRecordWithItsFullTextStaysWithinMemory(): void
    {
        if (!in_array('duckdb', \PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('Native PDO DuckDB required.');
        }
        $db = new \PDO('duckdb::memory:', options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $db->exec("SET memory_limit = '512MB'");
        $db->exec('SET threads = 2');
        $db->exec('CREATE TABLE item (id VARCHAR, dto_data VARCHAR)');
        $db->exec('CREATE TABLE page (id VARCHAR, row_id VARCHAR, seq INTEGER, url VARCHAR)');
        $db->exec("INSERT INTO page SELECT 'roll#' || i, 'roll', i, 'https://example.org/' || i || '.jpg' FROM range(1, 901) t(i)");
        $text = str_repeat('Tule Lake community analysis. ', 65_000);
        $insert = $db->prepare('INSERT INTO item VALUES (?, ?)');
        $insert->execute(['roll', json_encode(['ocrText' => $text, 'thumbnailUrl' => 'https://example.org/1.jpg', 'largeImageUrl' => 'https://example.org/cover.jpg'])]);
        $insert->execute(['pageless', json_encode(['thumbnailUrl' => 'https://example.org/1.jpg'])]);

        DuckDbFolioExporter::embedPages($db);

        $rows = $db->query('SELECT id, dto_data FROM item')->fetchAll(\PDO::FETCH_KEY_PAIR);
        $roll = json_decode($rows['roll'], true);
        self::assertSame($text, $roll['ocrText']);
        self::assertArrayNotHasKey('thumbnailUrl', $roll, 'a copy of a page is removed');
        self::assertSame('https://example.org/cover.jpg', $roll['largeImageUrl'], 'any other image is kept');
        self::assertSame(['thumbnailUrl' => 'https://example.org/1.jpg'], json_decode($rows['pageless'], true));
        self::assertSame(900, (int) $db->query("SELECT len(pages) FROM item WHERE id = 'roll'")->fetchColumn());
    }
}
