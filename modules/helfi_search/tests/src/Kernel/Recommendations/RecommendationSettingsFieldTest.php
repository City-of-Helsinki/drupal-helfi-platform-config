<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Kernel\Recommendations;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Field\WidgetInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\State\StateInterface;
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
 * Tests the recommendation settings field and its widget.
 */
#[Group('helfi_search')]
#[RunTestsInSeparateProcesses]
class RecommendationSettingsFieldTest extends KernelTestBase {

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
   * Tests that the field is added to the bundles that opted in.
   */
  public function testFieldDefinitions(): void {
    $fieldManager = $this->container->get(EntityFieldManagerInterface::class);

    $field = $fieldManager->getFieldDefinitions('entity_test_mulrevpub', 'entity_test_mulrevpub')[RecommendationSettings::FIELD_NAME] ?? NULL;
    $this->assertNotNull($field);
    $this->assertSame('helfi_recommendation_settings', $field->getType());
    $this->assertFalse($field->isTranslatable());
    $this->assertFalse($field->isDisplayConfigurable('form'));

    $this->assertArrayHasKey(RecommendationSettings::FIELD_NAME, $fieldManager->getFieldStorageDefinitions('entity_test_mulrevpub'));
    $this->assertArrayNotHasKey(RecommendationSettings::FIELD_NAME, $fieldManager->getFieldDefinitions('entity_test_mulrevpub', 'other'));
    $this->assertArrayNotHasKey(RecommendationSettings::FIELD_NAME, $fieldManager->getFieldStorageDefinitions('entity_test'));
  }

  /**
   * Tests that the values are saved and loaded.
   */
  public function testStorage(): void {
    $entity = EntityTestMulRevPub::create([
      RecommendationSettings::FIELD_NAME => [
        'show_in_recommendations' => FALSE,
        'show_block' => FALSE,
        'instances' => ['asuminen'],
        'content_types' => ['node' => ['page'], 'tpr_service' => ['tpr_service']],
      ],
    ]);
    $entity->save();

    $entity = EntityTestMulRevPub::load($entity->id());
    $this->assertEquals([
      'show_in_recommendations' => 0,
      'show_block' => 0,
      'instances' => ['asuminen'],
      'content_types' => ['node' => ['page'], 'tpr_service' => ['tpr_service']],
    ], $entity->get(RecommendationSettings::FIELD_NAME)->first()?->getValue());

    $settings = $this->container->get(RecommendationSettings::class);
    $this->assertFalse($settings->showBlock($entity));
    $this->assertSame(['asuminen'], $settings->instances($entity));

    // Empty values are not stored.
    $entity = EntityTestMulRevPub::create([RecommendationSettings::FIELD_NAME => ['instances' => []]]);
    $this->assertTrue($entity->get(RecommendationSettings::FIELD_NAME)->isEmpty());
  }

  /**
   * Tests the widget.
   */
  public function testWidget(): void {
    $this->container->get(StateInterface::class)->set('helfi_search.recommendations_default_show_block', FALSE);

    $entity = EntityTestMulRevPub::create();
    $display = EntityFormDisplay::collectRenderDisplay($entity, 'default');
    $this->assertNotNull($display->getComponent(RecommendationSettings::FIELD_NAME));

    $form = [];
    $formState = new FormState();
    $display->buildForm($entity, $form, $formState);

    $element = $form[RecommendationSettings::FIELD_NAME]['widget'][0];
    $this->assertSame('details', $element['#type']);
    // New entities use the default visibility.
    $this->assertFalse($element['show_block']['#default_value']);
    // New entities are recommended on other pages.
    $this->assertTrue($element['show_in_recommendations']['#default_value']);
    // Only core instances can be selected.
    $this->assertArrayHasKey(Project::ETUSIVU, $element['instances']['#options']);
    $this->assertArrayHasKey(Project::ASUMINEN, $element['instances']['#options']);
    $this->assertArrayNotHasKey(Project::PAATOKSET, $element['instances']['#options']);
    $this->assertArrayNotHasKey(Project::GRANTS, $element['instances']['#options']);
    $contentTypes = $element['content_types']['#options'];
    // Bundle label.
    $this->assertSame('Entity Test Bundle', $contentTypes['entity_test_mulrevpub:entity_test_mulrevpub']);
    // Label of the settings overrides the bundle label.
    $this->assertSame('Service', (string) $contentTypes['tpr_service:tpr_service']);
    // Bundles without a label use the machine name.
    $this->assertSame('fixed', $contentTypes['entity_test_mulrevpub:fixed']);
    $this->assertTrue($element['instances']['#access']);

    // Unchecked checkboxes are not stored.
    $widget = $display->getRenderer(RecommendationSettings::FIELD_NAME);
    $this->assertInstanceOf(WidgetInterface::class, $widget);
    $this->assertSame([
      [
        'show_in_recommendations' => FALSE,
        'show_block' => TRUE,
        'instances' => ['asuminen'],
        'content_types' => ['node' => ['page']],
      ],
    ], $widget->massageFormValues([
      [
        'show_in_recommendations' => 0,
        'show_block' => 1,
        'instances' => ['asuminen' => 'asuminen', 'etusivu' => 0],
        'content_types' => ['node:page' => 'node:page', 'node:news_item' => 0, 'unknown' => 'unknown'],
      ],
    ], $form, $formState));

    // Stored values are the defaults of the widget.
    $entity->set(RecommendationSettings::FIELD_NAME, [
      'show_in_recommendations' => FALSE,
      'show_block' => TRUE,
      'instances' => ['asuminen'],
      'content_types' => ['node' => ['page']],
    ]);
    $form = [];
    $display->buildForm($entity, $form, new FormState());
    $element = $form[RecommendationSettings::FIELD_NAME]['widget'][0];
    $this->assertTrue($element['show_block']['#default_value']);
    $this->assertFalse($element['show_in_recommendations']['#default_value']);
    $this->assertSame(['asuminen'], $element['instances']['#default_value']);
    $this->assertSame(['node:page'], $element['content_types']['#default_value']);

    // Settings that the bundle fixes are not shown.
    $entity = EntityTestMulRevPub::create(['type' => 'fixed']);
    $form = [];
    EntityFormDisplay::collectRenderDisplay($entity, 'default')->buildForm($entity, $form, new FormState());
    $element = $form[RecommendationSettings::FIELD_NAME]['widget'][0];
    $this->assertFalse($element['instances']['#access']);
    $this->assertFalse($element['content_types']['#access']);
  }

}
