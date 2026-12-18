<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Plugin\Field\FieldType;

use Drupal\Core\Field\Attribute\FieldType;
use Drupal\Core\Field\FieldItemBase;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\TypedData\DataDefinition;
use Drupal\Core\TypedData\MapDataDefinition;

/**
 * Stores the editor's recommendation settings of an entity.
 *
 * @property bool|int|null $show_in_recommendations
 *   Whether the entity is recommended on other pages. NULL counts as TRUE.
 * @property bool|int|null $show_block
 *   Whether the recommendations are shown. NULL uses the default.
 * @property string[]|null $instances
 *   Instances to recommend content from. Empty allows all.
 * @property array<string, string[]>|null $content_types
 *   Bundles to recommend, keyed by entity type. Empty allows all.
 *
 * @see \Drupal\helfi_search\Recommendations\RecommendationSettings
 */
#[FieldType(
  id: 'helfi_recommendation_settings',
  label: new TranslatableMarkup('Recommendation settings'),
  description: new TranslatableMarkup('Stores the settings of automatically recommended content.'),
  default_widget: 'helfi_recommendation_settings',
  no_ui: TRUE,
  cardinality: 1,
)]
final class RecommendationSettingsItem extends FieldItemBase {

  /**
   * {@inheritdoc}
   */
  public static function propertyDefinitions(FieldStorageDefinitionInterface $field_definition): array {
    $properties['show_in_recommendations'] = DataDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Show this page in recommendations for other pages', options: ['context' => 'Helfi search recommendations']));

    $properties['show_block'] = DataDefinition::create('boolean')
      ->setLabel(new TranslatableMarkup('Show automatically recommended content on this page', options: ['context' => 'Helfi search recommendations']));

    $properties['instances'] = MapDataDefinition::create()
      ->setLabel(new TranslatableMarkup('Instances to show recommendations from', options: ['context' => 'Helfi search recommendations']));

    $properties['content_types'] = MapDataDefinition::create()
      ->setLabel(new TranslatableMarkup('Allowed content types for recommendations', options: ['context' => 'Helfi search recommendations']));

    return $properties;
  }

  /**
   * {@inheritdoc}
   */
  public static function mainPropertyName(): ?string {
    return NULL;
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The schema.
   */
  public static function schema(FieldStorageDefinitionInterface $field_definition): array {
    return [
      'columns' => [
        'show_in_recommendations' => [
          'type' => 'int',
          'size' => 'tiny',
          'not null' => FALSE,
        ],
        'show_block' => [
          'type' => 'int',
          'size' => 'tiny',
          'not null' => FALSE,
        ],
        'instances' => [
          'description' => 'Serialized list of instances to recommend content from.',
          'type' => 'blob',
          'size' => 'normal',
          'serialize' => TRUE,
        ],
        'content_types' => [
          'description' => 'Serialized bundles to recommend, keyed by entity type.',
          'type' => 'blob',
          'size' => 'normal',
          'serialize' => TRUE,
        ],
      ],
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function isEmpty(): bool {
    return $this->get('show_in_recommendations')->getValue() === NULL
      && $this->get('show_block')->getValue() === NULL
      && !$this->get('instances')->getValue()
      && !$this->get('content_types')->getValue();
  }

}
