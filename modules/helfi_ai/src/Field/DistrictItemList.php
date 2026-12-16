<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\helfi_ai\District\DistrictGuessRepository;

/**
 * Reads the guessed district of an entity translation.
 *
 * The value is the last completed guess, also while a new guess is pending.
 *
 * @extends \Drupal\Core\Field\FieldItemList<\Drupal\Core\Field\Plugin\Field\FieldType\IntegerItem>
 */
class DistrictItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $entity = $this->getEntity();
    $id = $entity->id();

    if ($entity->isNew() || $id === NULL) {
      return;
    }
    // Typed data lists are not services, so there is no injection here.
    $record = \Drupal::service(DistrictGuessRepository::class)
      ->load($entity->getEntityTypeId(), (string) $id, $entity->language()->getId());

    if ($record?->district !== NULL) {
      $this->list[0] = $this->createItem(0, $record->district);
    }
  }

}
