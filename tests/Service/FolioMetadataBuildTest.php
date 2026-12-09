<?php

declare(strict_types=1);

namespace Survos\FolioBundle\Tests\Service;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use PHPUnit\Framework\TestCase;
use Survos\DataContracts\Metadata\DatasetDocument;
use Survos\DataContracts\Path\DataPaths;
use Survos\Folio\PropertyStore;
use Survos\FolioBundle\Command\FolioMigrateCommand;
use Survos\FolioBundle\DBAL\FolioConnectionWrapper;
use Survos\FolioBundle\Dto\FolioBuildInput;
use Survos\FolioBundle\Entity\Folio;
use Survos\FolioBundle\Service\FolioArchivePreparer;
use Survos\FolioBundle\Service\FolioDocsBuilder;
use Survos\FolioBundle\Service\FolioDtoTypeResolver;
use Survos\FolioBundle\Service\FolioFtsIndexer;
use Survos\FolioBundle\Service\FolioIngestService;
use Survos\FolioBundle\Service\FolioMigrator;
use Survos\FolioBundle\Service\FolioSchemaManager;
use Survos\FolioBundle\Service\FolioSchemaSnapshotter;
use Survos\FolioBundle\Service\FolioService;
use Survos\FolioBundle\Service\FolioSummaryService;
use Survos\FolioBundle\Service\FolioViewBuilder;
use Survos\JsonlBundle\Service\JsonlCountService;
use Survos\JsonlBundle\Service\JsonlStateService;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

final class FolioMetadataBuildTest extends TestCase
{
    private string $root;
    private FolioService $folios;
    private DataPaths $paths;

    protected function setUp(): void
    {
        $this->root = (getenv('FOLIO_TEST_ROOT') ?: sys_get_temp_dir()).'/folio-properties-'.bin2hex(random_bytes(5));
        $this->paths = new DataPaths($this->root);
        $config = ORMSetup::createAttributeMetadataConfiguration([__DIR__.'/../../src/Entity'], true);
        $config->enableNativeLazyObjects(true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy());
        $em = new EntityManager(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $this->root.'/unused.sqlite', 'wrapperClass' => FolioConnectionWrapper::class]), $config);
        $this->folios = new FolioService($em, new FolioSchemaManager(new ArrayAdapter()), $this->paths);
    }

    protected function tearDown(): void
    {
        $this->folios->closeActive();
        (new Filesystem())->remove($this->root);
    }

    public function testBuildAnnouncesTheFinalReadableArtifact(): void
    {
        $code = 'test/published';
        $dir = $this->paths->stageDir($code, 'normalized');
        (new Filesystem())->mkdir($dir);
        file_put_contents($dir.'/doc.jsonl', json_encode([
            \Survos\DataContracts\Vocabulary\ItemField::ID => '1',
            \Survos\DataContracts\Vocabulary\ItemField::TITLE => 'Published issue',
            \Survos\DataContracts\Vocabulary\ItemField::CONTENT_TYPE => \Survos\DataContracts\Metadata\ContentType::NEWSPAPER,
        ], JSON_THROW_ON_ERROR)."\n");

        $state = new JsonlStateService();
        $resolver = new FolioDtoTypeResolver();
        $ingest = new FolioIngestService($this->folios, $resolver, new FolioSummaryService(), new JsonlCountService($state));
        $views = new FolioViewBuilder();
        $preparer = new FolioArchivePreparer(
            new FolioSchemaSnapshotter($resolver),
            $views,
            new FolioDocsBuilder(),
        );
        $archive = new \Survos\FolioBundle\Service\FolioArchiveService($this->folios, new FolioFtsIndexer(), $preparer, $views);
        $builder = new \Survos\FolioBundle\Service\FolioBuilder($ingest, $this->folios, $archive, $preparer, $state);
        $input = new FolioBuildInput($code, ['doc' => $dir.'/doc.jsonl'], ['label' => 'Published fixture'], 'en');
        $result = $builder->build($input, archive: true);
        $finalPath = $this->folios->path($code);
        self::assertSame($finalPath, $result['path']);
        self::assertFileIsReadable($finalPath);
        self::assertFileDoesNotExist($finalPath.'.building');
        self::assertFileIsReadable($result['archive']['archive']);
        self::assertFileIsReadable($result['barePath']);
        $pdo = new \PDO('sqlite:file:'.$finalPath.'?mode=ro');
        self::assertSame(1, (int) $pdo->query('SELECT count(*) FROM item')->fetchColumn());
        self::assertSame(1, $result['rows']);
        unset($pdo);
        $before = hash_file('sha256', $finalPath);
        file_put_contents($dir.'/doc.jsonl', '');
        try {
            $builder->build($input);
            self::fail('An empty build must fail');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('empty folio', $e->getMessage());
        }
        self::assertSame($before, hash_file('sha256', $finalPath));
        self::assertFileDoesNotExist($finalPath.'.building');
        $state->closeAll();
    }

    public function testLinkTypesSharingACodeStayApart(): void
    {
        $code = 'test/tours';
        $dir = $this->paths->stageDir($code, 'normalized');
        (new Filesystem())->mkdir($dir);
        $jsonl = static fn (array $rows): string => implode('', array_map(static fn (array $r): string => json_encode($r, JSON_THROW_ON_ERROR)."\n", $rows));
        file_put_contents($dir.'/obj.jsonl', $jsonl([['id' => 'o1', 'label' => 'Statue', 'contentType' => 'object'], ['id' => 'o2', 'label' => 'Mine', 'contentType' => 'object']]));
        file_put_contents($dir.'/tour.jsonl', $jsonl([['id' => 't1', 'label' => 'Walk', 'contentType' => 'tour']]));
        file_put_contents($dir.'/per.jsonl', $jsonl([['id' => 'p1', 'label' => 'Ann', 'contentType' => 'person']]));
        file_put_contents($dir.'/linkType.jsonl', $jsonl([
            ['code' => 'has_stop', 'subjectCore' => 'tour', 'objectCore' => 'obj', 'forwardLabel' => 'Stops', 'reverseCode' => 'stop_of', 'reverseLabel' => 'On tour'],
            ['code' => 'has_stop', 'subjectCore' => 'per', 'objectCore' => 'obj'],
        ]));
        file_put_contents($dir.'/link.jsonl', $jsonl([
            ['predicate' => 'has_stop', 'subjectCore' => 'tour', 'subjectId' => 't1', 'objectCore' => 'obj', 'objectId' => 'o2', 'ordinal' => 2],
            ['predicate' => 'has_stop', 'subjectCore' => 'tour', 'subjectId' => 't1', 'objectCore' => 'obj', 'objectId' => 'o1', 'ordinal' => 1],
            ['predicate' => 'has_stop', 'subjectCore' => 'per', 'subjectId' => 'p1', 'objectCore' => 'obj', 'objectId' => 'o1'],
        ]));

        $state = new JsonlStateService();
        $resolver = new FolioDtoTypeResolver();
        $ingest = new FolioIngestService($this->folios, $resolver, new FolioSummaryService(), new JsonlCountService($state));
        $views = new FolioViewBuilder();
        $preparer = new FolioArchivePreparer(new FolioSchemaSnapshotter($resolver), $views, new FolioDocsBuilder());
        $archive = new \Survos\FolioBundle\Service\FolioArchiveService($this->folios, new FolioFtsIndexer(), $preparer, $views);
        $builder = new \Survos\FolioBundle\Service\FolioBuilder($ingest, $this->folios, $archive, $preparer, $state);
        $sources = ['obj' => $dir.'/obj.jsonl', 'tour' => $dir.'/tour.jsonl', 'per' => $dir.'/per.jsonl'];
        $builder->build(new FolioBuildInput($code, $sources, ['label' => 'Tours'], 'en', files: ['linkType' => $dir.'/linkType.jsonl', 'link' => $dir.'/link.jsonl']));
        $views->rebuild($this->folios->path($code));

        $pdo = new \PDO('sqlite:file:'.$this->folios->path($code).'?mode=ro');
        self::assertSame(['per:has_stop:obj' => 1, 'tour:has_stop:obj' => 2], array_map('intval', $pdo->query("SELECT t.left_core || ':' || t.code || ':' || t.right_core AS k, count(*) FROM link l JOIN link_type t ON t.id = l.link_type_id GROUP BY t.id ORDER BY k")->fetchAll(\PDO::FETCH_KEY_PAIR)));
        self::assertSame(['o1', 'o2'], $pdo->query('SELECT right_local_id FROM link_tour_has_stop_obj ORDER BY ordinal')->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(['p1'], $pdo->query('SELECT left_local_id FROM link_per_has_stop_obj')->fetchAll(\PDO::FETCH_COLUMN));
        unset($pdo);
        $state->closeAll();
    }

    public function testBuildRebuildAndFailurePreserveHumanMetadata(): void
    {
        $code = 'test/paper';
        $declaration = ['datasetKey' => $code, 'aggregator' => 'test', 'label' => 'Test paper', 'description' => 'An account of the town',
            'tags' => ['news'], 'extras' => ['contentType' => 'newspaper', 'titleRecord' => ['essay' => 'An essay', 'source' => 'https://example.org/title', 'subjectHeadings' => ['History']]]];
        $metadata = DatasetDocument::update([], $declaration, 'test.title')['dataset'];
        $dir = $this->paths->stageDir($code, 'normalized');
        (new Filesystem())->mkdir($dir);
        $stream = fopen($dir.'/doc.jsonl', 'w');
        $sample = getenv('FOLIO_TEST_JSONL') ? fopen(getenv('FOLIO_TEST_JSONL'), 'r') : null;
        for ($i = 0; $i < 200; ++$i) {
            $line = $sample ? fgets($sample) : json_encode(['id' => (string) $i, 'label' => 'Issue '.$i, 'contentType' => 'newspaper'], JSON_THROW_ON_ERROR)."\n";
            if (false === $line) {
                break;
            }
            fwrite($stream, $line);
        }
        $expectedRows = $i;
        self::assertGreaterThan(0, $expectedRows);
        if ($sample) {
            fclose($sample);
        }
        fclose($stream);
        $ingest = new FolioIngestService($this->folios, new FolioDtoTypeResolver(), new FolioSummaryService(), new JsonlCountService(new JsonlStateService()));
        $input = new FolioBuildInput($code, ['doc' => $dir.'/doc.jsonl'], $metadata, 'en');
        $build = function () use ($ingest, $input, $code, $expectedRows): void {
            $this->folios->buildAt($code);
            $result = $ingest->ingest($input, dispatchFinished: false);
            self::assertSame($expectedRows, $result['rows']);
            $this->folios->finalize();
            $this->folios->finishBuildAt($code);
        };
        $build();
        $ctx = $this->folios->context($code);
        $folio = $ctx->em->find(Folio::class, $code);
        self::assertSame('An account of the town', $folio->description);
        self::assertSame('An essay', $folio->get('title.essay'));
        self::assertSame('https://example.org/title', $folio->properties()['title.essay']->provenance['sourceRef']);
        $folio->set('description', 'Human correction', 'human', 'editor');
        $folio->set('custom.note', ['preserve' => true], 'import', 'external');
        $ctx->em->flush();
        $this->folios->finalize();
        $build();
        $ctx = $this->folios->context($code);
        $folio = $ctx->em->find(Folio::class, $code);
        self::assertSame('Human correction', $folio->description);
        self::assertSame('external', $folio->properties()['custom.note']->owner);
        self::assertSame($expectedRows, $folio->rowCount);
        $this->folios->finalize();
        $before = hash_file('sha256', $this->folios->path($code));
        $this->folios->buildAt($code);
        $this->folios->reset($code);
        $this->folios->discardBuildAt($code);
        self::assertSame($before, hash_file('sha256', $this->folios->path($code)), 'failed staged build leaves the live folio intact');
    }

    public function testPageTypesRoundTripAndInvalidBuildPreservesLiveFolio(): void
    {
        $code = 'test/pages';
        $dir = $this->paths->stageDir($code, 'normalized');
        (new Filesystem())->mkdir($dir);
        file_put_contents($dir.'/doc.jsonl', json_encode(['id' => '1', 'label' => 'Document', 'contentType' => 'document'], JSON_THROW_ON_ERROR)."\n");
        $pages = [];
        foreach (\Survos\Folio\Enum\PageType::cases() as $index => $type) {
            $pages[] = json_encode(new \Survos\FolioBundle\Dto\PageDto(
                coreCode: 'doc', localId: '1', url: 'https://example.org/page/'.$index,
                seq: $index + 1, type: $type,
            ), JSON_THROW_ON_ERROR);
        }
        file_put_contents($dir.'/page.jsonl', implode("\n", $pages)."\n");
        $ingest = new FolioIngestService($this->folios, new FolioDtoTypeResolver(), new FolioSummaryService(), new JsonlCountService(new JsonlStateService()));
        $input = new FolioBuildInput($code, ['doc' => $dir.'/doc.jsonl'], ['label' => 'Page types'], 'en', files: ['page' => $dir.'/page.jsonl']);
        $this->folios->buildAt($code);
        $ingest->ingest($input, dispatchFinished: false);
        $this->folios->finalize();
        $this->folios->finishBuildAt($code);
        $ctx = $this->folios->context($code);
        $entities = $ctx->em->getRepository(\Survos\FolioBundle\Entity\Page::class)->findBy([], ['seq' => 'ASC']);
        self::assertSame(\Survos\Folio\Enum\PageType::cases(), array_map(static fn ($page) => $page->type, $entities));
        self::assertSame(\Survos\Folio\Enum\PageType::Photo, \Survos\FolioBundle\Enum\PageType::Photo);
        $this->folios->finalize();
        $before = hash_file('sha256', $this->folios->path($code));
        $invalid = json_decode($pages[0], true, flags: JSON_THROW_ON_ERROR);
        $invalid[\Survos\DataContracts\Vocabulary\ItemField::TYPE] = 'object';
        file_put_contents($dir.'/page.jsonl', json_encode($invalid, JSON_THROW_ON_ERROR)."\n");
        $this->folios->buildAt($code);
        try {
            $ingest->ingest($input, dispatchFinished: false);
            self::fail('An object genre must never be accepted as a page type');
        } catch (\ValueError $e) {
            self::assertStringContainsString('object', $e->getMessage());
        } finally {
            $this->folios->discardBuildAt($code);
        }
        self::assertSame($before, hash_file('sha256', $this->folios->path($code)));
    }

    public function testInterruptedDirectResetCanRecoverOnRetry(): void
    {
        $code = 'test/recovery';
        $this->folios->reset($code);
        $ctx = $this->folios->context($code);
        $folio = $ctx->em->find(Folio::class, $code);
        $folio->set('description', 'Keep me', 'human', 'editor');
        $ctx->em->flush();
        $this->folios->finalize();
        $this->folios->reset($code); // Simulate stopping before context restored the snapshot.
        $this->folios->reset($code);
        $ctx = $this->folios->context($code);
        self::assertSame('Keep me', $ctx->em->find(Folio::class, $code)->description);
    }

    public function testMigrateCommandConvertsOnlyRequestedFile(): void
    {
        // migrate re-derives the schema, views and facets, so start from a real built folio and take its
        // metadata back to the legacy format: no property store, label on the folio row.
        $file = $this->buildFolio('test/legacy');
        $pdo = new \PDO('sqlite:'.$file, options: [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('DROP TABLE folio_property');
        $pdo->exec('ALTER TABLE folio ADD COLUMN label TEXT');
        $pdo->exec("UPDATE folio SET label = 'Legacy title'");
        $before = $pdo->query('SELECT * FROM item')->fetchAll(\PDO::FETCH_ASSOC);
        $command = new CommandTester(new FolioMigrateCommand(new FolioMigrator(new FolioArchivePreparer(new FolioSchemaSnapshotter(new FolioDtoTypeResolver()), new FolioViewBuilder(), new FolioDocsBuilder()), new FolioFtsIndexer())));
        self::assertSame(0, $command->execute(['--file' => $file]));
        self::assertSame('Legacy title', (new PropertyStore($pdo))->values()['label']);
        self::assertSame($before, $pdo->query('SELECT * FROM item')->fetchAll(\PDO::FETCH_ASSOC));
        self::assertSame('ok', $pdo->query('PRAGMA integrity_check')->fetchColumn());
    }

    /** A real, archived one-row folio; returns its file. */
    private function buildFolio(string $code): string
    {
        $dir = $this->paths->stageDir($code, 'normalized');
        (new Filesystem())->mkdir($dir);
        file_put_contents($dir.'/doc.jsonl', json_encode([
            \Survos\DataContracts\Vocabulary\ItemField::ID => '1',
            \Survos\DataContracts\Vocabulary\ItemField::TITLE => 'An issue',
            \Survos\DataContracts\Vocabulary\ItemField::CONTENT_TYPE => \Survos\DataContracts\Metadata\ContentType::NEWSPAPER,
        ], JSON_THROW_ON_ERROR)."\n");
        $state = new JsonlStateService();
        $resolver = new FolioDtoTypeResolver();
        $views = new FolioViewBuilder();
        $preparer = new FolioArchivePreparer(new FolioSchemaSnapshotter($resolver), $views, new FolioDocsBuilder());
        $archive = new \Survos\FolioBundle\Service\FolioArchiveService($this->folios, new FolioFtsIndexer(), $preparer, $views);
        $ingest = new FolioIngestService($this->folios, $resolver, new FolioSummaryService(), new JsonlCountService($state));
        $builder = new \Survos\FolioBundle\Service\FolioBuilder($ingest, $this->folios, $archive, $preparer, $state);
        $builder->build(new FolioBuildInput($code, ['doc' => $dir.'/doc.jsonl'], ['label' => 'Built label'], 'en'));
        $state->closeAll();
        $this->folios->closeActive();

        return $this->folios->path($code);
    }
}
