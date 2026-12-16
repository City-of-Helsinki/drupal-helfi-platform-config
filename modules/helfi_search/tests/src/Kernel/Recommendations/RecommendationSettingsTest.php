<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Kernel\Recommendations;

use Drupal\entity_test\Entity\EntityTestMulRevPub;
use Drupal\helfi_api_base\Environment\EnvironmentEnum;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_search\Recommendations\RecommendationSettings;
use Drupal\Tests\helfi_api_base\Traits\EnvironmentResolverTrait;
use Drupal\Tests\helfi_platform_config\Kernel\KernelTestBase;
use Drupal\Tests\helfi_search\Traits\RecommendationBundlesTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests reading the recommendation settings of an entity.
 */
#[Group('helfi_search')]
#[RunTestsInSeparateProcesses]
class RecommendationSettingsTest extends KernelTestBase {

  use EnvironmentResolverTrait;
  use RecommendationBundlesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'user',
    'field',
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
    $this->setActiveProject(Project::ETUSIVU, EnvironmentEnum::Local);
  }

  /**
   * Tests the visibility of the block.
   */
  public function testShowBlock(): void {
    $settings = $this->container->get(RecommendationSettings::class);
    $state = $this->container->get('state');

    // Entities without the settings field don't show the block.
    $this->assertFalse($settings->showBlock($this->createEntity(bundle: 'other')));

    // The default is used when the field has no value.
    $this->assertTrue($settings->showBlock($this->createEntity()));
    $this->assertTrue($settings->showBlock($this->createEntity(['show_block' => NULL, 'instances' => ['asuminen']])));
    $state->set('helfi_search.recommendations_default_show_block', FALSE);
    $this->assertFalse($settings->showBlock($this->createEntity()));

    // A stored value overrides the default.
    $this->assertTrue($settings->showBlock($this->createEntity(['show_block' => TRUE])));
    $state->set('helfi_search.recommendations_default_show_block', TRUE);
    $this->assertFalse($settings->showBlock($this->createEntity(['show_block' => FALSE])));
  }

  /**
   * Tests the instances.
   */
  public function testInstances(): void {
    $settings = $this->container->get(RecommendationSettings::class);
    $all = array_keys($settings->instanceOptions());

    // All core instances by default.
    $this->assertSame($all, $settings->instances($this->createEntity(bundle: 'other')));
    $this->assertSame($all, $settings->instances($this->createEntity()));

    // Instances that are not core instances are dropped.
    $this->assertSame([Project::ASUMINEN], $settings->instances($this->createEntity([
      'instances' => [Project::ASUMINEN, Project::GRANTS, 'unknown'],
    ])));

    // Instances fixed by the bundle override the stored value.
    $this->assertSame([Project::ETUSIVU], $settings->instances($this->createEntity([
      'instances' => [Project::ASUMINEN],
    ], bundle: 'fixed')));
  }

  /**
   * Tests the content types.
   */
  public function testContentTypes(): void {
    $settings = $this->container->get(RecommendationSettings::class);
    $all = $settings->allowedContentTypes();
    $this->assertSame(['entity_test_mulrevpub', 'fixed'], $all['entity_test_mulrevpub'] ?? NULL);

    // All bundles that opted in by default.
    $this->assertSame($all, $settings->contentTypes($this->createEntity(bundle: 'other')));
    $this->assertSame($all, $settings->contentTypes($this->createEntity()));

    $this->assertSame(
      ['entity_test_mulrevpub' => ['fixed']],
      $settings->contentTypes($this->createEntity([
        'content_types' => [
          'entity_test_mulrevpub' => ['fixed', 'other'],
          'unknown' => ['fixed'],
          'invalid' => 'fixed',
        ],
      ])),
    );

    // Only unknown content types: fall back to all allowed content types.
    $this->assertSame(
      $all,
      $settings->contentTypes($this->createEntity(['content_types' => ['entity_test_mulrevpub' => ['unknown']]])),
    );

    // Content types fixed by the bundle override the stored value.
    $this->assertSame(
      ['node' => ['news_item']],
      $settings->contentTypes($this->createEntity([
        'content_types' => ['entity_test_mulrevpub' => ['fixed']],
      ], bundle: 'fixed')),
    );
  }

  /**
   * Creates and saves a test entity.
   *
   * @param array<string, mixed> $value
   *   Value of the settings field.
   * @param string $bundle
   *   The bundle. The 'other' bundle has no settings field.
   */
  private function createEntity(array $value = [], string $bundle = 'entity_test_mulrevpub'): EntityTestMulRevPub {
    $values = ['type' => $bundle];
    if ($value) {
      $values[RecommendationSettings::FIELD_NAME] = $value;
    }

    $entity = EntityTestMulRevPub::create($values);
    $entity->save();

    return $entity;
  }

}
