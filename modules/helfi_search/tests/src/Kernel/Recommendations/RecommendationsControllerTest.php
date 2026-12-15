<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Kernel\Recommendations;

use Drupal\Core\Render\RendererInterface;
use Drupal\entity_test\Entity\EntityTestMulRevPub;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\helfi_api_base\Environment\EnvironmentEnum;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_search\Pipeline\Chunk;
use Drupal\helfi_search\Recommendations\RecommendationsController;
use Drupal\Tests\helfi_api_base\Traits\EnvironmentResolverTrait;
use Drupal\Tests\helfi_platform_config\Kernel\KernelTestBase;
use Drupal\Tests\helfi_platform_config\Traits\ElasticTrait;
use Drupal\Tests\helfi_search\Traits\EmbeddingStoreTrait;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Tests the recommendations controller.
 */
#[Group('helfi_search')]
#[RunTestsInSeparateProcesses]
class RecommendationsControllerTest extends KernelTestBase {

  use ElasticTrait;
  use EmbeddingStoreTrait;
  use EnvironmentResolverTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'language',
    'taxonomy',
    'entity_test',
    'search_api',
    'helfi_search',
    // Provides the field type of the recommendation settings.
    'helfi_recommendations',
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

    FieldStorageConfig::create([
      'field_name' => 'field_recommended_topics',
      'entity_type' => 'entity_test_mulrevpub',
      'type' => 'suggested_topics_reference',
    ])->save();

    FieldConfig::create([
      'field_name' => 'field_recommended_topics',
      'entity_type' => 'entity_test_mulrevpub',
      'bundle' => 'entity_test_mulrevpub',
    ])->save();
  }

  /**
   * Tests that hidden recommendations are denied.
   */
  public function testHidden(): void {
    $entity = EntityTestMulRevPub::create();
    $entity->set('field_recommended_topics', ['show_block' => 0]);

    $this->expectException(AccessDeniedHttpException::class);
    $this->createController([])->content($entity);
  }

  /**
   * Tests the rendered recommendations.
   */
  public function testContent(): void {
    $entity = $this->createEntity();

    // Values as they are in the index: URLs are relative to the instance.
    $build = $this->createController([
      $this->createElasticsearchResponse([
        'hits' => [
          'hits' => [
            [
              '_id' => 'site_etusivu/entity:node/1:en',
              '_score' => 1.23456,
              '_source' => [
                'label' => ['News result'],
                'url' => ['/en/news/first'],
                'instance' => ['etusivu'],
                'entity_type' => ['node'],
                'entity_bundle' => ['news_item'],
                'published_at' => ['1700000000'],
                'liftup_image_url' => ['/etusivu-assets/sites/default/files/image.jpg'],
              ],
            ],
            [
              '_id' => 'site_asuminen/entity:node/2:en',
              '_score' => 1.0,
              '_source' => [
                'label' => ['Page result'],
                'url' => ['/en/housing/page'],
                'instance' => ['asuminen'],
                'entity_type' => ['node'],
                'entity_bundle' => ['page'],
                'published_at' => ['1600000000'],
              ],
            ],
          ],
        ],
      ]),
    ])->content($entity);

    $this->assertSame('helfi_search_recommendations', $build['#theme']);
    $this->assertCount(2, $build['#rows']);

    [$news, $page] = $build['#rows'];
    $this->assertSame('News result', $news['title']);
    $this->assertSame('https://helfi-etusivu.docker.so/en/news/first', $news['url']);
    $this->assertSame(1700000000, $news['published_at']);
    $this->assertSame('http://helfi-etusivu:8080/etusivu-assets/sites/default/files/image.jpg', $news['image']['#uri']);

    // Only news shows the publish date.
    $this->assertSame('https://helfi-asuminen.docker.so/en/housing/page', $page['url']);
    $this->assertNull($page['published_at']);
    $this->assertArrayNotHasKey('image', $page);

    $this->assertSame(RecommendationsController::MAX_AGE, $build['#cache']['max-age']);
    $this->assertSame(['languages:language_content', 'url.path'], $build['#cache']['contexts']);
    // Recommended documents are invalidated when they are reindexed.
    $this->assertSame([
      ...$entity->getCacheTags(),
      'helfi_multisite_content:site_etusivu/entity:node/1:en',
      'helfi_multisite_content:site_asuminen/entity:node/2:en',
    ], $build['#cache']['tags']);

    // The rows can be rendered. The image is left out: downloading it is not
    // possible in tests.
    unset($build['#rows'][0]['image']);
    $html = (string) $this->container->get(RendererInterface::class)->renderInIsolation($build);
    $this->assertStringContainsString('href="https://helfi-etusivu.docker.so/en/news/first"', $html);
    $this->assertStringContainsString('href="https://helfi-asuminen.docker.so/en/housing/page"', $html);
  }

  /**
   * Tests that the editor's settings are used in the query.
   */
  public function testEditorSettings(): void {
    $entity = $this->createEntity([
      'show_block' => 1,
      'instances' => ['asuminen' => 'asuminen', 'etusivu' => 0],
      'content_types' => ['node|page' => 'node|page', 'node|news_item' => 0],
    ]);

    $history = [];
    $this->createController([
      $this->createElasticsearchResponse(['hits' => ['hits' => []]]),
    ], $history)->content($entity);

    $this->assertCount(1, $history);
    $body = json_decode((string) $history[0]['request']->getBody(), TRUE);
    $must = $body['knn'][0]['filter']['bool']['must'];

    $this->assertContains(['terms' => ['instance' => ['asuminen']]], $must);
    $this->assertContains([
      'bool' => [
        'should' => [
          [
            'bool' => [
              'must' => [
                ['term' => ['entity_type' => 'node']],
                ['terms' => ['entity_bundle' => ['page']]],
              ],
            ],
          ],
        ],
        'minimum_should_match' => 1,
      ],
    ], $must);
  }

  /**
   * Tests an empty result.
   */
  public function testNoResults(): void {
    $build = $this->createController([
      $this->createElasticsearchResponse(['hits' => ['hits' => []]]),
    ])->content($this->createEntity());

    $this->assertSame([], $build['#rows']);
    // New pages get embeddings in the background, so check again sooner.
    $this->assertSame(RecommendationsController::EMPTY_MAX_AGE, $build['#cache']['max-age']);
    $this->assertNotContains('helfi_multisite_content', array_map(
      static fn (string $tag): string => explode(':', $tag)[0],
      $build['#cache']['tags'],
    ));
  }

  /**
   * Tests that Elasticsearch failures render no recommendations.
   */
  public function testElasticsearchFailure(): void {

    $build = $this->createController([
      new ConnectException('Connection refused', new Request('POST', '/embeddings/_search')),
    ])->content($this->createEntity());

    $this->assertSame([], $build['#rows']);
    $this->assertSame(0, $build['#cache']['max-age']);
  }

  /**
   * Creates an entity that has chunks and shows recommendations.
   *
   * @param array<string, mixed> $settings
   *   The recommendation settings.
   */
  private function createEntity(array $settings = ['show_block' => 1]): EntityTestMulRevPub {
    $entity = EntityTestMulRevPub::create();
    $entity->save();
    $this->fillChunks($entity, [new Chunk(text: 'First')]);

    // The value is not saved: saving would create a suggested topics entity.
    $entity->set('field_recommended_topics', $settings);

    return $entity;
  }

  /**
   * Creates the controller with a mocked Elasticsearch client.
   *
   * @param array<int, \Psr\Http\Message\ResponseInterface|\Throwable> $responses
   *   Elasticsearch responses.
   * @param array<int, array<string, mixed>> $history
   *   Outgoing requests are appended here.
   */
  private function createController(array $responses, array &$history = []): RecommendationsController {
    $this->container->set('helfi_platform_config.etusivu_elastic_client', $this->createMockElasticsearchClient($responses, $history));

    return RecommendationsController::create($this->container);
  }

}
