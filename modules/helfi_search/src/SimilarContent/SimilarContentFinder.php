<?php

declare(strict_types=1);

namespace Drupal\helfi_search\SimilarContent;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\helfi_search\ChunkSimilaritySearch;
use Drupal\helfi_search\SimilarContent\DTO\SimilarDocument;

/**
 * Finds content that is similar to an entity.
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
    $hits = $this->search->search(
      $entity,
      filter: [
        'must_not' => [['terms' => ['entity_bundle' => self::EXCLUDED_BUNDLES]]],
      ],
      size: $size,
      similarity: self::SIMILARITY_THRESHOLD,
      source: ['label', 'url', 'instance', 'markdown'],
    );

    return array_map(SimilarDocument::fromHit(...), $hits);
  }

}
