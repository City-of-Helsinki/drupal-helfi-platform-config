<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Kernel\Recommendations;

use Drupal\entity_test\Entity\EntityTestMulRevPub;
use Drupal\helfi_api_base\Environment\EnvironmentEnum;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_platform_config\MultisiteSearch;
use Drupal\helfi_search\Pipeline\Chunk;
use Drupal\helfi_search\Recommendations\DTO\Recommendation;
use Drupal\helfi_search\Recommendations\RecommendationFinder;
use Drupal\Tests\helfi_api_base\Traits\EnvironmentResolverTrait;
use Drupal\Tests\helfi_platform_config\Kernel\KernelTestBase;
use Drupal\Tests\helfi_platform_config\Traits\ElasticTrait;
use Drupal\Tests\helfi_search\Traits\EmbeddingStoreTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the recommendation finder.
 */
#[Group('helfi_search')]
#[RunTestsInSeparateProcesses]
class RecommendationFinderTest extends KernelTestBase {

  use ElasticTrait;
  use EmbeddingStoreTrait;
  use EnvironmentResolverTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'user',
    'entity_test',
    'search_api',
    'helfi_search',
    'helfi_search_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_mulrevpub');
    $this->installSchema('helfi_search', ['helfi_search_chunk']);
    $this->setActiveProject(Project::ETUSIVU, EnvironmentEnum::Local);
  }

  /**
   * Tests the query and the result mapping.
   */
  public function testFind(): void {
    $entity = EntityTestMulRevPub::create();
    $entity->save();
    $this->fillChunks($entity, [new Chunk(text: 'First'), new Chunk(text: 'Second')]);

    $history = [];
    $this->container->set('helfi_platform_config.etusivu_elastic_client', $this->createMockElasticsearchClient([
      $this->createElasticsearchResponse([
        'hits' => [
          'hits' => [
            [
              '_id' => 'entity:node/1:en',
              '_score' => 1.5,
              '_source' => [
                'label' => ['First result'],
                'url' => ['/en/news/first'],
                'instance' => ['etusivu'],
                'entity_type' => ['node'],
                'entity_bundle' => ['news_item'],
                'published_at' => ['1700000000'],
                'liftup_image_url' => ['/etusivu-assets/sites/default/files/image.jpg'],
              ],
            ],
            // Hits without a title are skipped.
            [
              '_id' => 'entity:node/2:en',
              '_score' => 1.0,
              '_source' => ['url' => ['/en/second'], 'instance' => ['etusivu']],
            ],
            // Hits from unknown instances are skipped.
            [
              '_id' => 'entity:node/3:en',
              '_score' => 0.9,
              '_source' => ['label' => ['Unknown'], 'url' => ['/en/unknown'], 'instance' => ['unknown']],
            ],
            [
              '_id' => 'entity:node/4:en',
              '_score' => 0.8,
              '_source' => [
                'label' => ['Fourth result'],
                'url' => ['/en/housing/fourth'],
                'instance' => ['asuminen'],
                'entity_type' => ['node'],
                'entity_bundle' => ['page'],
                'published_at' => ['1600000000'],
              ],
            ],
            [
              '_id' => 'entity:node/5:en',
              '_score' => 0.7,
              '_source' => ['label' => ['Fifth'], 'url' => ['https://www.hel.fi/en/fifth'], 'instance' => ['etusivu']],
            ],
          ],
        ],
      ]),
    ], $history));

    $finder = $this->container->get(RecommendationFinder::class);

    $recommendations = $finder->find($entity);

    $this->assertEquals([
      new Recommendation(
        id: 'entity:node/1:en',
        title: 'First result',
        url: 'https://helfi-etusivu.docker.so/en/news/first',
        instance: 'etusivu',
        entityType: 'node',
        bundle: 'news_item',
        score: 1.5,
        publishedAt: 1700000000,
        imageUrl: 'http://helfi-etusivu:8080/etusivu-assets/sites/default/files/image.jpg',
      ),
      new Recommendation(
        id: 'entity:node/4:en',
        title: 'Fourth result',
        url: 'https://helfi-asuminen.docker.so/en/housing/fourth',
        instance: 'asuminen',
        entityType: 'node',
        bundle: 'page',
        score: 0.8,
        publishedAt: 1600000000,
      ),
      new Recommendation(
        id: 'entity:node/5:en',
        title: 'Fifth',
        url: 'https://www.hel.fi/en/fifth',
        instance: 'etusivu',
        entityType: '',
        bundle: '',
        score: 0.7,
      ),
    ], $recommendations);

    $this->assertCount(1, $history);
    $body = json_decode((string) $history[0]['request']->getBody(), TRUE);

    $filter = $body['knn'][0]['filter']['bool'] ?? [];
    $this->assertContains(['term' => ['search_api_language' => $entity->language()->getId()]], $filter['must']);

    $ownId = $this->container->get(MultisiteSearch::class)
      ->addPrefixToId('entity:entity_test_mulrevpub/' . $entity->id() . ':en');

    $this->assertContains(['ids' => ['values' => [$ownId]]], $filter['must_not']);

    $this->assertContains([
      'bool' => [
        'should' => [
          [
            'bool' => [
              'must' => [
                ['term' => ['entity_type' => 'node']],
                ['terms' => ['entity_bundle' => ['news_article', 'news_item', 'page']]],
              ],
            ],
          ],
          [
            'bool' => [
              'must' => [
                ['term' => ['entity_type' => 'tpr_service']],
                ['terms' => ['entity_bundle' => ['tpr_service']]],
              ],
            ],
          ],
          [
            'bool' => [
              'must' => [
                ['term' => ['entity_type' => 'entity_test_mulrevpub']],
                ['terms' => ['entity_bundle' => ['entity_test_mulrevpub', 'fixed']]],
              ],
            ],
          ],
        ],
        'minimum_should_match' => 1,
      ],
    ], $filter['must']);

    $must = $filter['must'];
    $this->assertIsArray($must);

    // Content that is hidden from recommendations is left out.
    $this->assertContains(['bool' => ['must_not' => [['term' => ['recommendable' => FALSE]]]]], $must);

    $instanceFilter = array_find($must, static fn (array $clause): bool => isset($clause['terms']['instance']));
    $this->assertIsArray($instanceFilter);
    $this->assertContains('etusivu', $instanceFilter['terms']['instance']);

    // Bundles with an age limit are limited by the publish date.
    $ageFilters = array_filter($must, static fn (array $clause): bool => isset($clause['bool']['should'][1]['range']));
    $this->assertCount(2, $ageFilters);
    $this->assertContains([
      'bool' => [
        'should' => [
          [
            'bool' => [
              'must_not' => [
                [
                  'bool' => [
                    'must' => [
                      ['term' => ['entity_type' => 'node']],
                      ['term' => ['entity_bundle' => 'news_item']],
                    ],
                  ],
                ],
              ],
            ],
          ],
          ['range' => ['published_at' => ['gte' => 'now-365d/d']]],
        ],
        'minimum_should_match' => 1,
      ],
    ], $must);
  }

  /**
   * Tests that entities without chunks are not searched.
   */
  public function testNoChunks(): void {
    $entity = EntityTestMulRevPub::create();
    $entity->save();

    $this->assertSame([], $this->container->get(RecommendationFinder::class)->find($entity));
  }

}
