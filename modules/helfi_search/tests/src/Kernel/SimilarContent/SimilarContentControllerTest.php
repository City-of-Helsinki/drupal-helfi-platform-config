<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Kernel\SimilarContent;

use Drupal\Core\Database\Connection;
use Drupal\entity_test\Entity\EntityTestMulRevChanged;
use Drupal\helfi_api_base\Environment\EnvironmentEnum;
use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_platform_config\MultisiteSearch;
use Drupal\helfi_search\ChunkSimilaritySearch;
use Drupal\helfi_search\EmbeddingModel;
use Drupal\helfi_search\Pipeline\Chunk;
use Drupal\helfi_search\SimilarContent\SimilarContentController;
use Drupal\helfi_search\SimilarContent\SimilarContentFinder;
use Drupal\Tests\helfi_api_base\Traits\EnvironmentResolverTrait;
use Drupal\Tests\helfi_platform_config\Kernel\KernelTestBase;
use Drupal\Tests\helfi_platform_config\Traits\ElasticTrait;
use Drupal\Tests\helfi_search\Traits\EmbeddingStoreTrait;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Tests the similar content controller.
 */
#[Group('helfi_search')]
#[RunTestsInSeparateProcesses]
class SimilarContentControllerTest extends KernelTestBase {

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
    $this->installEntitySchema('entity_test_mulrev_changed');
    $this->installSchema('helfi_search', ['helfi_search_chunk']);
    $this->setActiveProject(Project::LIIKENNE, EnvironmentEnum::Local);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Tests that the current page and the comparison pages are shown.
   */
  public function testView(): void {
    $entity = $this->createEntity();
    $fieldPrefix = EmbeddingModel::DEFAULT->fieldPrefix();
    $innerHits = [
      'chunk_0' => ['hits' => ['hits' => [['_nested' => ['field' => $fieldPrefix, 'offset' => 0]]]]],
    ];
    $bundleLabel = $this->container->get('entity_type.bundle.info')
      ->getBundleInfo('entity_test_mulrev_changed')['entity_test_mulrev_changed']['label'];

    $controller = $this->createController([
      $this->createElasticsearchResponse([
        'hits' => [
          'hits' => [
            [
              '_id' => 'site_etusivu/entity:node/1:en',
              '_source' => [
                'label' => ['Other page'],
                'url' => ['/comparison-page'],
                'instance' => [Project::ETUSIVU],
                'entity_type' => ['node'],
                'entity_bundle' => ['page'],
                'published_at' => [1717243200],
                'changed' => ['2025-12-09T12:00:00+00:00'],
                $fieldPrefix => [['content' => 'Matching chunk']],
              ],
              'inner_hits' => $innerHits,
            ],
            [
              '_id' => 'site_unknown/entity:tpr_service/1:en',
              '_source' => [
                'label' => ['Service page'],
                'instance' => ['unknown'],
                'entity_type' => ['tpr_service'],
                'entity_bundle' => ['tpr_service'],
                $fieldPrefix => [['content' => 'Service chunk']],
              ],
              'inner_hits' => $innerHits,
            ],
          ],
        ],
      ]),
    ]);

    $build = $controller->view($entity, 'en');

    $this->assertSame('helfi_search_similar_content', $build['#theme']);
    $this->assertEquals([
      'label' => 'Current page',
      'url' => $entity->toUrl()->toString(),
      'instance' => 'Urban environment and traffic',
      'type' => (string) $bundleLabel,
      'published' => NULL,
      'changed' => '12.3.2025',
      'matches' => [],
    ], $build['#page'], 'The current page has the active instance and the change date.');

    [$page, $service] = $build['#documents'];
    $this->assertSame('Frontpage', $page['instance']);
    $this->assertSame('page', $page['type'], 'A bundle without bundle info falls back to the bundle name.');
    $this->assertSame('1.6.2024', $page['published']);
    $this->assertSame('9.12.2025', $page['changed'], 'A date string is read as a timestamp.');
    $this->assertSame('Matching chunk', $page['matches'][0]['target']['match']);

    $this->assertSame('unknown', $service['instance'], 'An unknown instance falls back to its name.');
    $this->assertSame('Service', $service['type']);
    $this->assertNull($service['published']);
    $this->assertSame('', $service['url']);

    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('Current page', $html);
    $this->assertStringContainsString('Other page', $html);
    $this->assertStringContainsString('Instance: Frontpage', $html);
    $this->assertStringContainsString('published 1.6.2024', $html);
    $this->assertStringContainsString('<mark class="similar-content__mark">Matching chunk</mark>', $html);
    $this->assertStringContainsString('Hit #2', $html);

    $this->assertSame('Similar content (2 results)', (string) $controller->title($entity, 'en'));
  }

  /**
   * Tests that a failed search shows no comparison pages.
   */
  public function testSearchFailure(): void {
    $entity = $this->createEntity();
    $controller = $this->createController([
      new Response(500, $this->elasticsearchResponseHeaders(), '{}'),
    ]);

    $this->assertSame('Similar content (0 results)', (string) $controller->title($entity, 'en'));

    $build = $controller->view($entity, 'en');
    $this->assertSame([], $build['#documents']);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('No similar content found.', $html);
  }

  /**
   * Tests that a missing translation is not found.
   */
  public function testMissingTranslation(): void {
    $entity = $this->createEntity();
    $controller = $this->createController([]);

    $this->expectException(NotFoundHttpException::class);
    $controller->view($entity, 'fi');
  }

  /**
   * Tests that the title of a missing translation is not found.
   */
  public function testMissingTranslationTitle(): void {
    $entity = $this->createEntity();
    $controller = $this->createController([]);

    $this->expectException(NotFoundHttpException::class);
    $controller->title($entity, 'fi');
  }

  /**
   * Creates the current page with one chunk.
   */
  private function createEntity(): EntityTestMulRevChanged {
    $entity = EntityTestMulRevChanged::create([
      'name' => 'Current page',
      'changed' => 1741780800,
    ]);
    $entity->save();
    $this->fillChunks($entity, [new Chunk(text: 'First', snippet: 'First chunk')]);

    return $entity;
  }

  /**
   * Builds the controller with a mocked Elasticsearch client.
   *
   * @param array<int, \Psr\Http\Message\ResponseInterface|\Throwable> $responses
   *   Elasticsearch responses.
   */
  private function createController(array $responses): SimilarContentController {
    return new SimilarContentController(
      new SimilarContentFinder(new ChunkSimilaritySearch(
        $this->container->get(Connection::class),
        $this->container->get(MultisiteSearch::class),
        $this->createMockElasticsearchClient($responses),
      )),
      $this->container->get(EnvironmentResolverInterface::class),
      $this->container->get('date.formatter'),
      $this->container->get('entity_type.bundle.info'),
      new NullLogger(),
    );
  }

}
