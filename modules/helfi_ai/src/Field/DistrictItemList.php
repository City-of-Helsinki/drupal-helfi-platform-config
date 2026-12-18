<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\helfi_ai\District\DistrictStorage;

/**
 * Reads the guessed district of an entity translation.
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
    if ($entity->isNew()) {
      return;
    }
    // Typed data lists are not services, so there is no injection here.
    $row = \Drupal::service(DistrictStorage::class)
      ->get($entity->getEntityTypeId(), (string) $entity->id(), $entity->language()->getId());

    if (isset($row['district'])) {
      $this->list[0] = $this->createItem(0, $row['district']);
    }
  }

}
