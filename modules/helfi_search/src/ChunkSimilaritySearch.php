<?php

declare(strict_types=1);

namespace Drupal\helfi_search;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\helfi_platform_config\MultisiteSearch;
use Drupal\helfi_search\Elasticsearch\Hit;
use Drupal\search_api\Utility\Utility;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Searches documents that are similar to an entity's stored chunks.
 */
final class ChunkSimilaritySearch {

  use DocumentKeyTrait;

  /**
   * Number of KNN candidates per shard, per chunk.
   */
  private const int NUM_CANDIDATES = 50;

  public function __construct(
    private readonly Connection $database,
    private readonly MultisiteSearch $multisiteSearch,
    #[Autowire(service: 'helfi_platform_config.etusivu_elastic_client')]
    private readonly Client $elasticClient,
  ) {
  }

  /**
   * Searches documents whose chunks are similar to the entity's chunks.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity to compare.
   * @param array{must?: array<mixed>, must_not?: array<mixed>} $filter
   *   Additional filter for the KNN filter.
   * @param int $size
   *   Maximum number of documents to return.
   * @param float $similarity
   *   Minimum raw cosine similarity of a matching chunk.
   * @param string[] $source
   *   The source fields to return.
   * @param int|null $k
   *   Nearest neighbours per chunk. A larger value lets documents that are
   *   moderately similar to many chunks rank higher.
   *
   * @return list<\Drupal\helfi_search\Elasticsearch\Hit>
   *   The Elasticsearch hits. Empty if the entity has no stored chunks.
   *
   * @throws \Elastic\Elasticsearch\Exception\ElasticsearchException
   * @throws \Elastic\Transport\Exception\TransportException
   *
   * @see https://www.elastic.co/docs/solutions/search/vector/knn#_search_multiple_knn_fields
   */
  public function search(
    ContentEntityInterface $entity,
    array $filter,
    int $size,
    float $similarity,
    array $source,
    ?int $k = NULL,
  ): array {
    $k ??= $size;
    $model = EmbeddingModel::DEFAULT;

    $query = $this->database->select(self::CHUNK_TABLE, 'c')
      ->fields('c', ['vector']);

    $rows = self::keyCondition($query, $entity)
      ->condition('model', $model->value)
      ->orderBy('delta')
      ->execute()
      ->fetchCol();

    $vectors = array_values(array_map(Vector::unpack(...), $rows));
    if (!$vectors) {
      return [];
    }

    $language = $entity->language()->getId();
    $ownId = $this->multisiteSearch->addPrefixToId(Utility::createCombinedId(
      'entity:' . $entity->getEntityTypeId(),
      $entity->id() . ':' . $language,
    ));

    $bool = [
      'must' => [
        ['term' => ['search_api_language' => $language]],
        ...($filter['must'] ?? []),
      ],
      'must_not' => [
        ['ids' => ['values' => [$ownId]]],
        ...($filter['must_not'] ?? []),
      ],
    ];

    $knn = array_map(static fn (array $vector): array => [
      'field' => $model->fieldPrefix() . '.vector',
      'query_vector' => $vector,
      'k' => $k,
      'num_candidates' => max(self::NUM_CANDIDATES, $k),
      // Raw cosine similarity floor.
      'similarity' => $similarity,
      'filter' => ['bool' => $bool],
    ], $vectors);

    $response = $this->elasticClient->search([
      'index' => QueryBuilder::EMBEDDINGS_INDEX,
      'body' => [
        'knn' => $knn,
        'size' => $size,
        '_source' => $source,
      ],
    ]);
    assert($response instanceof Elasticsearch);

    $hits = $response->asArray()['hits']['hits'] ?? [];

    return array_values(array_map(
      static fn (array $hit): Hit => new Hit($hit),
      array_filter($hits, is_array(...)),
    ));
  }

}
