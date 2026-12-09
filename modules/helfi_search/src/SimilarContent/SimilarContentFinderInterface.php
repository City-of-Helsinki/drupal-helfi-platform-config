<?php

declare(strict_types=1);

namespace Drupal\helfi_search\SimilarContent;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\helfi_search\EmbeddingModel;

/**
 * Finds content that is similar to an entity.
 */
interface SimilarContentFinderInterface {

  /**
   * Finds documents that have chunks similar to the entity's chunks.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity to compare.
   * @param \Drupal\helfi_search\EmbeddingModel $model
   *   The model the chunks were embedded with.
   * @param int $size
   *   Maximum number of documents to return.
   *
   * @return \Drupal\helfi_search\SimilarContent\SimilarDocument[]
   *   The similar documents, most similar first.
   *
   * @throws \Elastic\Elasticsearch\Exception\ElasticsearchException
   * @throws \Elastic\Transport\Exception\TransportException
   */
  public function findSimilar(ContentEntityInterface $entity, EmbeddingModel $model = EmbeddingModel::DEFAULT, int $size = 10): array;

  /**
   * Reads the entity's stored markdown.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity to read.
   *
   * @return string|null
   *   The markdown of the whole document, or NULL if it has not been
   *   processed yet.
   */
  public function getMarkdown(ContentEntityInterface $entity): ?string;

}
