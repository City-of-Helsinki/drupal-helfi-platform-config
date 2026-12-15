<?php

declare(strict_types=1);

namespace Drupal\helfi_search\SimilarContent;

use Drupal\Component\Utility\Unicode;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\helfi_search\ChunkSimilaritySearch;
use Drupal\helfi_search\Elasticsearch\Hit;
use Drupal\helfi_search\EmbeddingModel;
use Drupal\helfi_search\SimilarContent\DTO\SimilarDocument;

/**
 * Finds content that is similar to an entity.
 *
 * @phpstan-import-type SimilarMatch from SimilarDocument
 * @phpstan-import-type SimilarChunks from SimilarDocument
 */
final readonly class SimilarContentFinder {

  /**
   * Minimum cosine similarity for a chunk to count as similar content.
   */
  private const float SIMILARITY_THRESHOLD = 0.75;

  /**
   * Default maximum number of similar documents to return.
   */
  private const int SIZE = 10;

  /**
   * Bundles that are never reported as similar content.
   */
  private const array EXCLUDED_BUNDLES = ['news_item', 'news_article'];

  /**
   * Maximum characters of chunks what is shown before and after a match.
   */
  private const int CONTEXT_LENGTH = 100;

  public function __construct(
    private ChunkSimilaritySearch $search,
  ) {
  }

  /**
   * Finds documents that have chunks similar to the entity's chunks.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity to compare.
   * @param int $size
   *   Maximum number of documents to return.
   *
   * @return \Drupal\helfi_search\SimilarContent\DTO\SimilarDocument[]
   *   The similar documents, most similar first.
   *
   * @throws \Elastic\Elasticsearch\Exception\ElasticsearchException
   * @throws \Elastic\Transport\Exception\TransportException
   */
  public function findSimilar(ContentEntityInterface $entity, int $size = self::SIZE): array {
    $fieldPrefix = EmbeddingModel::DEFAULT->fieldPrefix();

    $hits = $this->search->search(
      $entity,
      filter: [
        'must_not' => [['terms' => ['entity_bundle' => self::EXCLUDED_BUNDLES]]],
      ],
      size: $size,
      similarity: self::SIMILARITY_THRESHOLD,
      source: [
        'label',
        'url',
        'instance',
        'entity_type',
        'entity_bundle',
        'published_at',
        'changed',
        $fieldPrefix . '.content',
      ],
      innerHits: TRUE,
    );

    if (!$hits) {
      return [];
    }

    $chunks = $this->search->snippets($entity);

    $documents = [];
    foreach ($hits as $hit) {
      $matches = $this->matches($hit, $chunks, $fieldPrefix);

      // Skip documents without chunks above the similarity floor.
      if (!$matches) {
        continue;
      }
      $documents[] = SimilarDocument::fromHit($hit, $matches);
    }

    return $documents;
  }

  /**
   * Pairs the chunks of the entity with the closest chunks of a hit.
   *
   * @param \Drupal\helfi_search\Elasticsearch\Hit $hit
   *   The hit.
   * @param list<string> $chunks
   *   The chunks of the entity.
   * @param string $fieldPrefix
   *   The embeddings field of the model.
   *
   * @return list<SimilarMatch>
   *   The matching chunks with the chunks before and after them.
   */
  private function matches(Hit $hit, array $chunks, string $fieldPrefix): array {
    $hitChunks = $hit->nestedStrings($fieldPrefix, 'content');

    $matches = [];
    foreach ($chunks as $delta => $chunk) {
      $offset = $hit->innerHitOffset(ChunkSimilaritySearch::INNER_HITS_PREFIX . $delta);

      // Skip chunks that did not return the hit.
      if ($offset === NULL || ($hitChunks[$offset] ?? '') === '' || $chunk === '') {
        continue;
      }
      $matches[] = [
        'source' => self::context($chunks, $delta),
        'target' => self::context($hitChunks, $offset),
      ];
    }

    return $matches;
  }

  /**
   * Gets a chunk and parts of the surrounding chunks.
   *
   * @param list<string> $chunks
   *   The chunks of a page.
   * @param int $delta
   *   The position of the chunk.
   *
   * @return SimilarChunks
   *   The chunks.
   */
  private static function context(array $chunks, int $delta): array {
    $before = $chunks[$delta - 1] ?? '';

    // Keep the whole words from the end of the chunk before.
    if (mb_strlen($before) > self::CONTEXT_LENGTH) {
      $before = '…' . preg_replace('/^\S*\s+/u', '', mb_substr($before, -self::CONTEXT_LENGTH));
    }

    return [
      'before' => $before,
      'match' => $chunks[$delta],
      'after' => Unicode::truncate($chunks[$delta + 1] ?? '', self::CONTEXT_LENGTH, TRUE, TRUE),
    ];
  }

}
