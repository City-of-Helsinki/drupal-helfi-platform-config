<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Unit\Recommendations;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\State\StateInterface;
use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_api_base\Environment\ProjectMetadata;
use Drupal\helfi_api_base\Environment\ProjectRoleEnum;
use Drupal\helfi_search\Recommendations\RecommendationSettings;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the recommendation settings.
 */
#[Group('helfi_search')]
class RecommendationSettingsTest extends UnitTestCase {

  /**
   * Tests the visibility of the block.
   */
  public function testShowBlock(): void {
    $settings = $this->createSettings(defaultShowBlock: FALSE);

    // Entities without the settings field don't show the block.
    $this->assertFalse($settings->showBlock($this->createEntity(NULL)));

    // The default is used when the field has no value.
    $this->assertFalse($settings->showBlock($this->createEntity([])));
    $this->assertTrue($this->createSettings()->showBlock($this->createEntity([])));

    // A stored value overrides the default.
    $this->assertTrue($settings->showBlock($this->createEntity([['show_block' => 1]])));
    $this->assertFalse($this->createSettings()->showBlock($this->createEntity([['show_block' => 0]])));
  }

  /**
   * Tests the instances.
   */
  public function testInstances(): void {
    $settings = $this->createSettings();

    // All core instances by default.
    $this->assertSame(['etusivu', 'asuminen'], $settings->instances($this->createEntity(NULL)));

    // Unchecked and unknown options are dropped.
    $this->assertSame(['asuminen'], $settings->instances($this->createEntity([
      ['instances' => ['asuminen' => 'asuminen', 'etusivu' => 0, 'rekry' => 'rekry', 'unknown' => 'unknown']],
    ])));

    // News is always recommended from etusivu.
    $this->assertSame(['etusivu'], $settings->instances($this->createEntity([
      ['instances' => ['asuminen' => 'asuminen']],
    ], bundle: 'news_item')));
  }

  /**
   * Tests the content types.
   */
  public function testContentTypes(): void {
    $settings = $this->createSettings();

    $this->assertSame(RecommendationSettings::ALLOWED_CONTENT_TYPES, $settings->contentTypes($this->createEntity(NULL)));

    $this->assertSame(
      ['node' => ['page'], 'tpr_service' => ['tpr_service']],
      $settings->contentTypes($this->createEntity([
        [
          'content_types' => [
            'node|page' => 'node|page',
            'node|news_item' => 0,
            'node|landing_page' => 'node|landing_page',
            'tpr_service|tpr_service' => 'tpr_service|tpr_service',
            'invalid' => 'invalid',
          ],
        ],
      ])),
    );

    // Only unknown content types: fall back to all allowed content types.
    $this->assertSame(
      RecommendationSettings::ALLOWED_CONTENT_TYPES,
      $settings->contentTypes($this->createEntity([['content_types' => ['node|unknown' => 'node|unknown']]])),
    );

    // News only recommends news.
    $this->assertSame(
      ['node' => RecommendationSettings::NEWS_BUNDLES],
      $settings->contentTypes($this->createEntity([['content_types' => ['node|page' => 'node|page']]], bundle: 'news_article')),
    );
  }

  /**
   * Creates the settings service.
   */
  private function createSettings(bool $defaultShowBlock = TRUE): RecommendationSettings {
    $metadata = new ProjectMetadata('https://github.com/city-of-helsinki/something');

    $environmentResolver = $this->createMock(EnvironmentResolverInterface::class);
    $environmentResolver->method('getProjects')->willReturn([
      Project::ETUSIVU => new Project(Project::ETUSIVU, $metadata, roles: [ProjectRoleEnum::Core]),
      Project::ASUMINEN => new Project(Project::ASUMINEN, $metadata, roles: [ProjectRoleEnum::Core]),
      Project::REKRY => new Project(Project::REKRY, $metadata),
    ]);

    $state = $this->createMock(StateInterface::class);
    $state->method('get')
      ->with(RecommendationSettings::DEFAULT_SHOW_BLOCK_STATE, TRUE)
      ->willReturn($defaultShowBlock);

    return new RecommendationSettings($environmentResolver, $state);
  }

  /**
   * Creates an entity.
   *
   * @param list<array<string, mixed>>|null $values
   *   Values of the settings field, or NULL if the entity has no such field.
   * @param string $bundle
   *   The node bundle.
   */
  private function createEntity(?array $values, string $bundle = 'page'): ContentEntityInterface {
    $definitions = [];

    $title = $this->createMock(FieldDefinitionInterface::class);
    $title->method('getType')->willReturn('string');
    $definitions['title'] = $title;

    $entity = $this->createMock(ContentEntityInterface::class);
    $entity->method('getEntityTypeId')->willReturn('node');
    $entity->method('bundle')->willReturn($bundle);

    if ($values !== NULL) {
      $field = $this->createMock(FieldDefinitionInterface::class);
      $field->method('getType')->willReturn(RecommendationSettings::FIELD_TYPE);
      $definitions['field_recommended_topics'] = $field;

      $items = $this->createMock(FieldItemListInterface::class);
      $items->method('getValue')->willReturn($values);
      $entity->method('get')->with('field_recommended_topics')->willReturn($items);
    }

    $entity->method('getFieldDefinitions')->willReturn($definitions);

    return $entity;
  }

}
