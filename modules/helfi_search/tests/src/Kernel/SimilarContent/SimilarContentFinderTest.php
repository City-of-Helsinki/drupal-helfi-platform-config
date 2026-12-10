<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Kernel\SimilarContent;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Database\Connection;
use Drupal\entity_test\Entity\EntityTestMulRevPub;
use Drupal\helfi_platform_config\MultisiteSearch;
use Drupal\helfi_search\EmbeddingModel;
use Drupal\helfi_search\Pipeline\Chunk;
use Drupal\helfi_search\SimilarContent\SimilarContentFinder;
use Drupal\Tests\helfi_platform_config\Kernel\KernelTestBase;
use Drupal\Tests\helfi_platform_config\Traits\ElasticTrait;
use Drupal\Tests\helfi_search\Traits\EmbeddingStoreTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the similar content finder.
 */
#[Group('helfi_search')]
#[RunTestsInSeparateProcesses]
class SimilarContentFinderTest extends KernelTestBase {

  use ElasticTrait;
  use EmbeddingStoreTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'entity_test',
    'search_api',
    'helfi_search',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test_mulrevpub');
    $this->installSchema('helfi_search', ['helfi_search_chunk']);
  }

  /**
   * Tests that the closest chunks are paired with the chunks of the entity.
   */
  public function testMatches(): void {
    $entity = EntityTestMulRevPub::create();
    $entity->save();
    $this->fillChunks($entity, [
      new Chunk(text: 'First', snippet: 'First snippet'),
      new Chunk(text: 'Second', snippet: 'Second snippet'),
    ]);

    $fieldPrefix = EmbeddingModel::DEFAULT->fieldPrefix();
    $innerHit = fn (string $content): array => [
      'hits' => ['hits' => [['fields' => [$fieldPrefix => [['content' => [$content]]]]]]],
    ];

    $history = [];
    $finder = new SimilarContentFinder(
      $this->container->get(Connection::class),
      $this->container->get(MultisiteSearch::class),
      $this->createMockElasticsearchClient([
        $this->createElasticsearchResponse([
          'hits' => [
            'hits' => [
              [
                '_id' => 'entity:node/1:en',
                'inner_hits' => [
                  'chunk_0' => ['hits' => ['hits' => []]],
                  'chunk_1' => $innerHit('Matching snippet'),
                ],
              ],
              [
                '_id' => 'entity:node/2:en',
                'inner_hits' => [
                  'chunk_0' => ['hits' => ['hits' => []]],
                  'chunk_1' => ['hits' => ['hits' => []]],
                ],
              ],
            ],
          ],
        ]),
      ], $history),
    );

    $documents = $finder->findSimilar($entity);

    $this->assertCount(1, $documents, 'A document without matching chunks is skipped.');
    $this->assertSame([['source' => 'Second snippet', 'target' => 'Matching snippet']], $documents[0]->matches);

    // Every chunk asks for its closest chunk under its own name.
    $body = Json::decode((string) $history[0]['request']->getBody());
    $this->assertSame(['chunk_0', 'chunk_1'], array_column(array_column($body['knn'], 'inner_hits'), 'name'));
  }

}
