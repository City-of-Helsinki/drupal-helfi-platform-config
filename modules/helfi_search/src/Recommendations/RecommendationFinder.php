<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Recommendations;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Utility\Error;
use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Drupal\helfi_search\ChunkSimilaritySearch;
use Drupal\helfi_search\Recommendations\DTO\Recommendation;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Finds recommended content for an entity with a vector search.
 */
final readonly class RecommendationFinder {

  /**
   * Minimum cosine similarity for a chunk to count as related content.
   */
  public const float SIMILARITY_THRESHOLD = 0.6;

  /**
   * Default number of recommendations.
   */
  public const int LIMIT = 3;

  /**
   * Nearest neighbours per chunk.
   */
  public const int K = 20;

  public function __construct(
    private ChunkSimilaritySearch $search,
    private RecommendationSettings $settings,
    private EnvironmentResolverInterface $environmentResolver,
    #[Autowire(service: 'logger.channel.helfi_search')]
    private LoggerInterface $logger,
  ) {
  }

  /**
   * Finds recommendations for the entity.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $translation
   *   The entity, in the translation to find recommendations for.
   * @param int $limit
   *   Maximum number of recommendations.
   *
   * @return \Drupal\helfi_search\Recommendations\DTO\Recommendation[]
   *   The recommendations, most relevant first. The URLs are absolute.
   *
   * @throws \Elastic\Elasticsearch\Exception\ElasticsearchException
   * @throws \Elastic\Transport\Exception\TransportException
   */
  public function find(ContentEntityInterface $translation, int $limit = self::LIMIT): array {
    $hits = $this->search->search(
      $translation,
      filter: ['must' => $this->buildFilter($translation)],
      size: $limit,
      similarity: self::SIMILARITY_THRESHOLD,
      source: ['label', 'url', 'instance', 'entity_type', 'entity_bundle', 'published_at', 'liftup_image_url'],
      // K should be larger than the limit, so that documents that are similar
      // to many chunks of the page can outrank a document that is very similar
      // to one chunk.
      k: max(self::K, $limit),
    );

    $recommendations = [];

    foreach ($hits as $hit) {
      try {
        $recommendation = Recommendation::fromHit($hit);

        if ($recommendation->hasRelativeUrls()) {
          $recommendation = $recommendation->withAbsoluteUrls($this->environmentResolver->getEnvironment(
            $recommendation->instance,
            $this->environmentResolver->getActiveEnvironmentName(),
          ));
        }

        $recommendations[] = $recommendation;
      }
      catch (\InvalidArgumentException $e) {
        Error::logException($this->logger, $e);
      }
    }

    return $recommendations;
  }

  /**
   * Builds the filter clauses from the entity's recommendation settings.
   *
   * @return list<array<string, mixed>>
   *   The bool must clauses.
   */
  private function buildFilter(ContentEntityInterface $entity): array {
    $contentTypes = [];
    foreach ($this->settings->contentTypes($entity) as $entityType => $bundles) {
      $contentTypes[] = [
        'bool' => [
          'must' => [
            ['term' => ['entity_type' => $entityType]],
            ['terms' => ['entity_bundle' => array_values($bundles)]],
          ],
        ],
      ];
    }

    $filter = [
      // Leave out content that editors hid from recommendations.
      ['bool' => ['must_not' => [['term' => ['recommendable' => FALSE]]]]],
    ];

    // Leave out content that is older than its bundle allows. Other content
    // is recommended regardless of its publish date.
    foreach ($this->settings->getBundles() as $bundle) {
      if ($bundle->recommendedForDays === NULL) {
        continue;
      }

      $filter[] = [
        'bool' => [
          'should' => [
            [
              'bool' => [
                'must_not' => [
                  [
                    'bool' => [
                      'must' => [
                        ['term' => ['entity_type' => $bundle->entityType]],
                        ['term' => ['entity_bundle' => $bundle->bundle]],
                      ],
                    ],
                  ],
                ],
              ],
            ],
            ['range' => ['published_at' => ['gte' => sprintf('now-%dd/d', $bundle->recommendedForDays)]]],
          ],
          'minimum_should_match' => 1,
        ],
      ];
    }

    // Without known content types, recommend any content.
    if ($contentTypes) {
      $filter[] = ['bool' => ['should' => $contentTypes, 'minimum_should_match' => 1]];
    }

    // Without known instances, recommend content from any instance.
    if ($instances = $this->settings->instances($entity)) {
      $filter[] = ['terms' => ['instance' => $instances]];
    }

    return $filter;
  }

}
