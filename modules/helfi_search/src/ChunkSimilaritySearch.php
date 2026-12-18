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

  /**
   * Prefix of the inner hits name of a chunk, followed by the chunk delta.
   */
  public const string INNER_HITS_PREFIX = 'chunk_';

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
   * @param bool $innerHits
   *   Whether to return the position of the closest chunk of each hit per
   *   entity chunk, as inner hits named INNER_HITS_PREFIX . delta.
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
    bool $innerHits = FALSE,
  ): array {
    $k ??= $size;
    $model = EmbeddingModel::DEFAULT;

    $vectors = array_map(Vector::unpack(...), $this->chunkColumn($entity, 'vector'));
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

    $knn = [];
    foreach ($vectors as $delta => $vector) {
      $clause = [
        'field' => $model->fieldPrefix() . '.vector',
        'query_vector' => $vector,
        'k' => $k,
        'num_candidates' => max(self::NUM_CANDIDATES, $k),
        // Raw cosine similarity floor.
        'similarity' => $similarity,
        'filter' => ['bool' => $bool],
      ];

      if ($innerHits) {
        // Return the position of the closest chunk under a unique name.
        $clause['inner_hits'] = [
          'name' => self::INNER_HITS_PREFIX . $delta,
          '_source' => FALSE,
          'size' => 1,
        ];
      }

      $knn[] = $clause;
    }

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

  /**
   * Gets the snippets of the entity's stored chunks.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   *
   * @return list<string>
   *   The snippets by chunk delta, as used in the inner hits names.
   */
  public function snippets(ContentEntityInterface $entity): array {
    return array_map(strval(...), $this->chunkColumn($entity, 'snippet'));
  }

  /**
   * Reads a column of the entity's stored chunks.
   *
   * @return list<mixed>
   *   The values ordered by delta.
   */
  private function chunkColumn(ContentEntityInterface $entity, string $column): array {
    $query = $this->database->select(self::CHUNK_TABLE, 'c')
      ->fields('c', [$column]);

    $rows = self::keyCondition($query, $entity)
      ->condition('model', EmbeddingModel::DEFAULT->value)
      ->orderBy('delta')
      ->execute()
      ->fetchCol();

    return array_values($rows);
  }

}
