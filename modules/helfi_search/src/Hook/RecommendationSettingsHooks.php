<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Hook;

use Drupal\Core\Entity\EntityDefinitionUpdateManagerInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\entity\BundleFieldDefinition;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_search\Recommendations\DTO\RecommendationSettingsBundle;
use Drupal\helfi_search\Recommendations\LegacySettingsMigrator;
use Drupal\helfi_search\Recommendations\RecommendationSettings;

/**
 * Adds the recommendation settings field to bundles that opt in.
 */
final readonly class RecommendationSettingsHooks {

  public function __construct(
    private RecommendationSettings $settings,
    private EntityDefinitionUpdateManagerInterface $entityDefinitionUpdateManager,
  ) {
  }

  /**
   * Implements hook_helfi_recommendation_settings_bundles().
   *
   * Content can be recommended from any instance, so the shared content types
   * should be declared in a module that is enabled on all instances that use
   * recommendations.
   *
   * @return \Drupal\helfi_search\Recommendations\DTO\RecommendationSettingsBundle[]
   *   The bundles.
   */
  #[Hook('helfi_recommendation_settings_bundles')]
  public static function recommendationSettingsBundles(): array {
    return [
      new RecommendationSettingsBundle(
        'node',
        'news_article',
        // News only recommends other news from etusivu.
        instances: [Project::ETUSIVU],
        contentTypes: ['node' => ['news_article', 'news_item']],
        recommendedForDays: 365,
        showPublishDate: TRUE,
      ),
      new RecommendationSettingsBundle(
        'node',
        'news_item',
        instances: [Project::ETUSIVU],
        contentTypes: ['node' => ['news_article', 'news_item']],
        recommendedForDays: 365,
        showPublishDate: TRUE,
      ),
      new RecommendationSettingsBundle('node', 'page'),
      new RecommendationSettingsBundle(
        'tpr_service',
        'tpr_service',
        label: new TranslatableMarkup('Service', options: ['context' => 'Helfi search recommendations']),
      ),
    ];
  }

  /**
   * Builds the field definition.
   */
  private static function fieldDefinition(string $entityTypeId, string $bundle): BundleFieldDefinition {
    return BundleFieldDefinition::create('helfi_recommendation_settings')
      ->setName(RecommendationSettings::FIELD_NAME)
      ->setLabel(new TranslatableMarkup('Automatically recommended content', options: ['context' => 'Helfi search recommendations']))
      ->setProvider('helfi_search')
      ->setTargetEntityTypeId($entityTypeId)
      ->setTargetBundle($bundle)
      ->setTranslatable(FALSE)
      ->setRevisionable(FALSE)
      ->setDisplayOptions('form', [
        'type' => 'helfi_recommendation_settings',
        'weight' => 1000,
      ])
      ->setDisplayConfigurable('form', FALSE)
      ->setDisplayConfigurable('view', FALSE);
  }

  /**
   * Implements hook_entity_field_storage_info().
   *
   * @return array<string, \Drupal\Core\Field\FieldStorageDefinitionInterface>
   *   The field storage definitions.
   */
  #[Hook('entity_field_storage_info')]
  public function entityFieldStorageInfo(EntityTypeInterface $entityType): array {
    foreach ($this->settings->getBundles() as $configured) {
      if ($configured->entityType === $entityType->id()) {
        return [RecommendationSettings::FIELD_NAME => self::fieldDefinition($configured->entityType, $configured->bundle)];
      }
    }

    return [];
  }

  /**
   * Implements hook_entity_bundle_field_info().
   *
   * @phpstan-return array<string, \Drupal\Core\Field\FieldDefinitionInterface>
   */
  #[Hook('entity_bundle_field_info')]
  public function entityBundleFieldInfo(EntityTypeInterface $entityType, string $bundle): array {
    if (!$this->settings->getBundle($entityType->id(), $bundle)) {
      return [];
    }

    return [RecommendationSettings::FIELD_NAME => self::fieldDefinition($entityType->id(), $bundle)];
  }

  /**
   * Implements hook_entity_bundle_field_info_alter().
   *
   * @param array<string, \Drupal\Core\Field\FieldDefinitionInterface> $fields
   *   The field definitions.
   * @param \Drupal\Core\Entity\EntityTypeInterface $entityType
   *   The entity type.
   * @param string $bundle
   *   The bundle.
   *
   * @todo Remove together with the helfi_recommendations module.
   */
  #[Hook('entity_bundle_field_info_alter')]
  public function hideLegacySettingsField(array &$fields, EntityTypeInterface $entityType, string $bundle): void {
    $legacy = $fields[LegacySettingsMigrator::LEGACY_FIELD_NAME] ?? NULL;

    if (!$legacy instanceof BaseFieldDefinition || !isset($fields[RecommendationSettings::FIELD_NAME])) {
      return;
    }

    $legacy->setDisplayOptions('form', ['region' => 'hidden']);
  }

  /**
   * Implements hook_entity_bundle_create().
   */
  #[Hook('entity_bundle_create')]
  public function entityBundleCreate(string $entityTypeId, string $bundle): void {
    if (!$this->settings->getBundle($entityTypeId, $bundle)) {
      return;
    }

    if ($this->entityDefinitionUpdateManager->getFieldStorageDefinition(RecommendationSettings::FIELD_NAME, $entityTypeId)) {
      return;
    }

    $this->entityDefinitionUpdateManager->installFieldStorageDefinition(
      RecommendationSettings::FIELD_NAME,
      $entityTypeId,
      'helfi_search',
      self::fieldDefinition($entityTypeId, $bundle),
    );
  }

}
