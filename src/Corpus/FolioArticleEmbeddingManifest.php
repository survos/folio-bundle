<?php

declare(strict_types=1);

namespace Survos\FolioBundle\Corpus;

use Survos\AiEmbedBundle\EmbeddingService;
use Survos\DataContracts\Vocabulary\ItemField;
use Survos\DataContracts\Vocabulary\PeriodicalVocabulary;
use Survos\FolioBundle\Entity\Core;

/** Prepare content-addressed embedding requests from the existing article projection, without changing it. */
final class FolioArticleEmbeddingManifest
{
    public function prepare(\PDO $folio, string $folioCode, string $folioSha256, EmbeddingService $embeddings, int $maxTokens = 6000): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $folioSha256)) {
            throw new \InvalidArgumentException('A source folio SHA-256 is required.');
        }
        $q = $folio->prepare('SELECT local_id,label,CAST(dto_data AS JSON)::VARCHAR AS data FROM item WHERE core_id=? ORDER BY local_id');
        $q->execute([Core::id($folioCode, PeriodicalVocabulary::ARTICLE_CORE)]);
        $documents = [];
        while ($row = $q->fetch(\PDO::FETCH_ASSOC)) {
            $data = json_decode($row['data'], true, flags: JSON_THROW_ON_ERROR);
            if (!in_array($data[ItemField::RECORD_KIND], ['article', 'obituary', 'public-notice', 'public_notice', 'legal_notice'], true)) {
                continue;
            }
            $result = $embeddings->ensureDocumentEmbedding($folioCode.':article:'.$row['local_id'], $row['label'], $data[ItemField::OCR_TEXT], $maxTokens);
            $documents[] = ['id' => $row['local_id'], 'issueId' => $data[ItemField::ISSUE_ID], 'kind' => $data[ItemField::RECORD_KIND],
                'title' => $row['label'], 'textSha256' => hash('sha256', $data[ItemField::OCR_TEXT]),
                'documentId' => $result['documentId'], 'chunks' => $result['chunks']];
        }
        if (!$documents) {
            throw new \InvalidArgumentException('No article, obituary or public-notice records in the selected folio.');
        }

        return ['version' => 1, 'folio' => $folioCode, 'folioSha256' => $folioSha256,
            'profile' => (array) $embeddings->profile, 'profileId' => $embeddings->profile->id(), 'documents' => $documents];
    }
}
