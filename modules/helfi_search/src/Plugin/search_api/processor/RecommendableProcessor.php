<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Plugin\search_api\processor;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helfi_search\Recommendations\RecommendationSettings;
use Drupal\search_api\Attribute\SearchApiProcessor;
use Drupal\search_api\Datasource\DatasourceInterface;
use Drupal\search_api\Item\ItemInterface;
use Drupal\search_api\Processor\ProcessorPluginBase;
use Drupal\search_api\Processor\ProcessorProperty;

/**
 * Indexes whether the entity is recommended on other pages.
 */
#[SearchApiProcessor(
  id: 'helfi_search_recommendable',
  label: new TranslatableMarkup('Recommendable'),
  description: new TranslatableMarkup('Indexes whether the entity is recommended on other pages.'),
  stages: [
    'add_properties' => 0,
  ],
)]
final class RecommendableProcessor extends ProcessorPluginBase {

  /**
   * The indexed property.
   */
  public const string PROPERTY = 'recommendable';

  /**
   * {@inheritdoc}
   */
  public function getPropertyDefinitions(?DatasourceInterface $datasource = NULL): array {
    $properties = [];

    if (!$datasource) {
      $properties[self::PROPERTY] = new ProcessorProperty([
        'label' => $this->t('Recommendable'),
        'description' => $this->t('Whether the entity is recommended on other pages.'),
        'type' => 'boolean',
        'processor_id' => $this->getPluginId(),
      ]);
    }

    return $properties;
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param \Drupal\search_api\Item\ItemInterface<mixed> $item
   */
  public function addFieldValues(ItemInterface $item): void {
    $entity = $item->getOriginalObject()?->getValue();
    if (!$entity instanceof ContentEntityInterface) {
      return;
    }

    $value = TRUE;

    // Entities without the field or a saved value are recommended.
    if ($entity->hasField(RecommendationSettings::FIELD_NAME)) {
      $value = (bool) ($entity->get(RecommendationSettings::FIELD_NAME)->first()?->get('show_in_recommendations')->getValue() ?? TRUE);
    }

    $fields = $this->getFieldsHelper()
      ->filterForPropertyPath($item->getFields(FALSE), NULL, self::PROPERTY);
    foreach ($fields as $field) {
      $field->addValue($value);
    }
  }

}
