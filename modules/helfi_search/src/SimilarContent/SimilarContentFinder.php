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

  /**
   * Prefix of the inner hits name of a chunk.
   */
  private const string INNER_HITS_PREFIX = 'chunk_';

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
      ->fields('c', ['vector', 'snippet']);

    $rows = self::keyCondition($query, $entity)
      ->condition('model', $model->value)
      ->orderBy('delta')
      ->execute()
      ->fetchAll();

    if (!$rows) {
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
    $fieldPrefix = $model->fieldPrefix();
    $knn = [];
    $snippets = [];
    foreach (array_values($rows) as $delta => $row) {
      $snippets[self::INNER_HITS_PREFIX . $delta] = (string) $row->snippet;
      $knn[] = [
        'field' => $fieldPrefix . '.vector',
        'query_vector' => Vector::unpack($row->vector),
        'k' => $size,
        'num_candidates' => max(self::NUM_CANDIDATES, $size),
        // Raw cosine similarity floor.
        'similarity' => self::SIMILARITY_THRESHOLD,
        'filter' => $filter,
        // Return the closest chunk of each hit under a unique name.
        'inner_hits' => [
          'name' => self::INNER_HITS_PREFIX . $delta,
          '_source' => FALSE,
          'fields' => [$fieldPrefix . '.content'],
          'size' => 1,
        ],
      ];
    }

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

    $documents = [];
    foreach ($response->asArray()['hits']['hits'] ?? [] as $hit) {
      $matches = $this->matches($hit, $snippets, $fieldPrefix);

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
   * @param array<string, mixed> $hit
   *   The hit.
   * @param array<string, string> $snippets
   *   The chunk snippets of the entity keyed by inner hits name.
   * @param string $fieldPrefix
   *   The embeddings field of the model.
   *
   * @return list<array{source: string, target: string}>
   *   The matching snippets.
   */
  private function matches(array $hit, array $snippets, string $fieldPrefix): array {
    $matches = [];

    foreach ($hit['inner_hits'] ?? [] as $name => $group) {
      $target = $group['hits']['hits'][0]['fields'][$fieldPrefix][0]['content'][0] ?? '';
      $source = $snippets[$name] ?? '';

      // Skip clauses that did not return the hit.
      if (!is_string($target) || $target === '' || $source === '') {
        continue;
      }
      $matches[] = ['source' => $source, 'target' => $target];
    }

    return $matches;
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
