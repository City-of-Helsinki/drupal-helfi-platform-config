<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Kernel\SimilarContent;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Database\Connection;
use Drupal\entity_test\Entity\EntityTestMulRevPub;
use Drupal\helfi_platform_config\MultisiteSearch;
use Drupal\helfi_search\ChunkSimilaritySearch;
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
      new Chunk(text: 'First', snippet: 'First chunk'),
      new Chunk(text: 'Second', snippet: 'Second chunk'),
      new Chunk(text: 'Third', snippet: 'Third chunk lorem ipsum dolor sit amet, consectetur adipiscing elit. Pellentesque feugiat pretium lacus, vel aliquam mauris.'),
    ]);

    $fieldPrefix = EmbeddingModel::DEFAULT->fieldPrefix();
    $innerHit = fn (int $offset): array => [
      'hits' => ['hits' => [['_nested' => ['field' => $fieldPrefix, 'offset' => $offset]]]],
    ];
    $noInnerHit = ['hits' => ['hits' => []]];

    $history = [];
    $finder = new SimilarContentFinder(new ChunkSimilaritySearch(
      $this->container->get(Connection::class),
      $this->container->get(MultisiteSearch::class),
      $this->createMockElasticsearchClient([
        $this->createElasticsearchResponse([
          'hits' => [
            'hits' => [
              [
                '_id' => 'entity:node/1:en',
                '_source' => [
                  $fieldPrefix => [
                    ['content' => 'Lorem ipsum dolor sit amet, consectetur adipiscing elit. Pellentesque feugiat pretium lacus, vel aliquam mauris vivamus.'],
                    ['content' => 'Matching'],
                    ['content' => 'After'],
                  ],
                ],
                'inner_hits' => [
                  'chunk_0' => $innerHit(0),
                  'chunk_1' => $innerHit(1),
                  'chunk_2' => $noInnerHit,
                ],
              ],
              [
                '_id' => 'entity:node/2:en',
                'inner_hits' => [
                  'chunk_0' => $noInnerHit,
                  'chunk_1' => $noInnerHit,
                  'chunk_2' => $noInnerHit,
                ],
              ],
            ],
          ],
        ]),
      ], $history),
    ));

    $documents = $finder->findSimilar($entity);

    $this->assertCount(1, $documents, 'A document without matching chunks is skipped.');
    $this->assertSame([
      [
        'source' => [
          'before' => '',
          'match' => 'First chunk',
          'after' => 'Second chunk',
        ],
        'target' => [
          'before' => '',
          'match' => 'Lorem ipsum dolor sit amet, consectetur adipiscing elit. Pellentesque feugiat pretium lacus, vel aliquam mauris vivamus.',
          'after' => 'Matching',
        ],
      ],
      [
        'source' => [
          'before' => 'First chunk',
          'match' => 'Second chunk',
          'after' => 'Third chunk lorem ipsum dolor sit amet, consectetur adipiscing elit. Pellentesque feugiat pretium…',
        ],
        'target' => [
          'before' => '…amet, consectetur adipiscing elit. Pellentesque feugiat pretium lacus, vel aliquam mauris vivamus.',
          'match' => 'Matching',
          'after' => 'After',
        ],
      ],
    ], $documents[0]->matches, 'Each match has the shortened chunks before and after it.');

    // Every chunk asks for its closest chunk under its own name.
    $body = Json::decode((string) $history[0]['request']->getBody());
    $this->assertSame(['chunk_0', 'chunk_1', 'chunk_2'], array_column(array_column($body['knn'], 'inner_hits'), 'name'));
  }

}
