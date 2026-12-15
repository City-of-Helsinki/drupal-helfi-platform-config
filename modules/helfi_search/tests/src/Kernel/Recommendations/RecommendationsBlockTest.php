<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Kernel\Recommendations;

use Drupal\Core\Entity\EntityInterface;
use Drupal\entity_test\Entity\EntityTestMulRevPub;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\helfi_platform_config\EntityVersionMatcher;
use Drupal\helfi_search\Plugin\Block\RecommendationsBlock;
use Drupal\Tests\helfi_platform_config\Kernel\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the recommendations block.
 */
#[Group('helfi_search')]
#[RunTestsInSeparateProcesses]
class RecommendationsBlockTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'user',
    'field',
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
   * Tests the block without an entity.
   */
  public function testNoEntity(): void {
    $block = $this->createBlock(NULL);

    $this->assertSame([], $block->build());
    $this->assertFalse($block->access($this->createUser()));
  }

  /**
   * Tests the block of an entity that shows recommendations.
   */
  public function testBuild(): void {
    $entity = EntityTestMulRevPub::create();
    $entity->save();
    $entity->set('field_recommended_topics', ['show_block' => 1]);

    $block = $this->createBlock($entity);
    $this->assertTrue($block->access($this->createUser()));

    $build = $block->build();
    $this->assertSame(
      '/helfi-search/recommendations/entity_test_mulrevpub/' . $entity->id(),
      $build['recommendations']['#attributes']['data-hx-get'],
    );
    $this->assertSame('load', $build['recommendations']['#attributes']['data-hx-trigger']);
  }

  /**
   * Tests that the block is hidden when the editor has turned it off.
   */
  public function testAccess(): void {
    $entity = EntityTestMulRevPub::create();
    $entity->set('field_recommended_topics', ['show_block' => 0]);
    $this->assertFalse($this->createBlock($entity)->access($this->createUser()));

    // Entities without the settings field don't show the block.
    $this->assertFalse($this->createBlock(EntityTestMulRevPub::create(['type' => 'other']))->access($this->createUser()));
  }

  /**
   * Creates the block for the entity of the current page.
   */
  private function createBlock(?EntityInterface $entity): RecommendationsBlock {
    $matcher = $this->createMock(EntityVersionMatcher::class);
    $matcher->method('getType')->willReturn(['entity_version' => 'canonical', 'entity' => $entity ?? FALSE]);
    $this->container->set('helfi_platform_config.entity_version_matcher', $matcher);

    return RecommendationsBlock::create($this->container, [], 'helfi_search_recommendations', ['provider' => 'helfi_search']);
  }

}
