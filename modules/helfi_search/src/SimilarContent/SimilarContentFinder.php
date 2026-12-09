<?php

declare(strict_types=1);

namespace Drupal\helfi_search\SimilarContent;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\helfi_platform_config\MultisiteSearch;
use Drupal\helfi_search\DocumentKeyTrait;
use Drupal\helfi_search\EmbeddingModel;
use Drupal\helfi_search\QueryBuilder;
use Drupal\helfi_search\Vector;
use Drupal\search_api\Utility\Utility;
use Elastic\Elasticsearch\Client;
use Elastic\Elasticsearch\Response\Elasticsearch;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Finds content that is similar to an entity.
 */
final class SimilarContentFinder implements SimilarContentFinderInterface {

  use DocumentKeyTrait;

  /**
   * Minimum cosine similarity for a chunk to count as similar content.
   */
  private const float SIMILARITY_THRESHOLD = 0.75;

  /**
   * Default maximum number of similar documents to return.
   */
  private const int SIZE = 10;

  /**
   * Number of KNN candidates per shard, per chunk.
   */
  private const int NUM_CANDIDATES = 50;

  /**
   * Bundles that are never reported as similar content.
   */
  private const array EXCLUDED_BUNDLES = ['news_item', 'news_article'];

  public function __construct(
    private readonly Connection $database,
    private readonly MultisiteSearch $multisiteSearch,
    #[Autowire(service: 'helfi_platform_config.etusivu_elastic_client')]
    private readonly Client $elasticClient,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function findSimilar(ContentEntityInterface $entity, EmbeddingModel $model = EmbeddingModel::DEFAULT, int $size = self::SIZE): array {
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

    $filter = [
      'bool' => [
        'must' => [['term' => ['search_api_language' => $language]]],
        'must_not' => [
          ['ids' => ['values' => [$ownId]]],
          ['terms' => ['entity_bundle' => self::EXCLUDED_BUNDLES]],
        ],
      ],
    ];

    // One KNN clause per chunk. Elasticsearch merges the clauses into a
    // single hit list and sums the scores of a document that several clauses
    // return, so the result is ranked by overall similarity to the entity.
    // https://www.elastic.co/docs/solutions/search/vector/knn#_search_multiple_knn_fields
    $knn = array_map(static fn (array $vector): array => [
      'field' => $model->fieldPrefix() . '.vector',
      'query_vector' => $vector,
      'k' => $size,
      'num_candidates' => max(self::NUM_CANDIDATES, $size),
      // Raw cosine similarity floor.
      'similarity' => self::SIMILARITY_THRESHOLD,
      'filter' => $filter,
    ], $vectors);

    $response = $this->elasticClient->search([
      'index' => QueryBuilder::EMBEDDINGS_INDEX,
      'body' => [
        'knn' => $knn,
        'size' => $size,
        '_source' => [
          'label',
          'url',
          'instance',
          'markdown',
          'entity_type',
          'entity_bundle',
          'published_at',
          'changed',
        ],
      ],
    ]);
    assert($response instanceof Elasticsearch);

    return array_map(
      SimilarDocument::fromHit(...),
      array_values($response->asArray()['hits']['hits'] ?? []),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getMarkdown(ContentEntityInterface $entity): ?string {
    $query = $this->database->select(self::DOCUMENT_TABLE, 'd')
      ->fields('d', ['markdown']);

    $markdown = self::keyCondition($query, $entity)
      ->execute()
      ->fetchField();

    return is_string($markdown) ? $markdown : NULL;
  }

}
