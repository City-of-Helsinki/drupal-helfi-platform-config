<?php

declare(strict_types=1);

namespace Drupal\helfi_search\SimilarContent;

use Drupal\Component\Utility\Unicode;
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
 *
 * @phpstan-import-type SimilarMatch from SimilarDocument
 * @phpstan-import-type SimilarChunks from SimilarDocument
 */
final class SimilarContentFinder {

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

  /**
   * Maximum characters of chunks what is shown before and after a match.
   */
  private const int CONTEXT_LENGTH = 100;

  public function __construct(
    private readonly Connection $database,
    private readonly MultisiteSearch $multisiteSearch,
    #[Autowire(service: 'helfi_platform_config.etusivu_elastic_client')]
    private readonly Client $elasticClient,
  ) {
  }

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
    $chunks = [];
    foreach (array_values($rows) as $delta => $row) {
      $chunks[] = (string) $row->snippet;
      $knn[] = [
        'field' => $fieldPrefix . '.vector',
        'query_vector' => Vector::unpack($row->vector),
        'k' => $size,
        'num_candidates' => max(self::NUM_CANDIDATES, $size),
        // Raw cosine similarity floor.
        'similarity' => self::SIMILARITY_THRESHOLD,
        'filter' => $filter,
        // Return the position of the closest chunk under a unique name.
        'inner_hits' => [
          'name' => self::INNER_HITS_PREFIX . $delta,
          '_source' => FALSE,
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
          'entity_type',
          'entity_bundle',
          'published_at',
          'changed',
          $fieldPrefix . '.content',
        ],
      ],
    ]);
    assert($response instanceof Elasticsearch);

    $documents = [];
    foreach ($response->asArray()['hits']['hits'] ?? [] as $hit) {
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
   * @param array<string, mixed> $hit
   *   The hit.
   * @param list<string> $chunks
   *   The chunks of the entity.
   * @param string $fieldPrefix
   *   The embeddings field of the model.
   *
   * @return list<SimilarMatch>
   *   The matching chunks with the chunks before and after them.
   */
  private function matches(array $hit, array $chunks, string $fieldPrefix): array {
    $hitChunks = [];
    foreach ($hit['_source'][$fieldPrefix] ?? [] as $hitChunk) {
      $hitChunks[] = is_string($hitChunk['content'] ?? NULL) ? $hitChunk['content'] : '';
    }

    $matches = [];
    foreach ($chunks as $delta => $chunk) {
      $offset = $hit['inner_hits'][self::INNER_HITS_PREFIX . $delta]['hits']['hits'][0]['_nested']['offset'] ?? NULL;

      // Skip chunks that did not return the hit.
      if (!is_int($offset) || ($hitChunks[$offset] ?? '') === '' || $chunk === '') {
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
