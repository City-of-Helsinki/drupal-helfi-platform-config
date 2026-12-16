<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\search_api\Plugin\search_api\datasource\ContentEntityTrackingManager;

/**
 * Brings caches and search indexes up to date after a guess changes.
 *
 * Storing a guess does not save the entity, so nothing else notices it.
 */
class DistrictGuessIndexer {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ?ContentEntityTrackingManager $trackingManager = NULL,
  ) {
  }

  /**
   * Refreshes an entity translation after its guess has changed.
   *
   * Page caches are not invalidated: nothing renders the district, and a
   * backfill must not purge thousands of pages.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $translation
   *   The entity translation.
   */
  public function refresh(ContentEntityInterface $translation): void {
    $entityTypeId = $translation->getEntityTypeId();
    $id = (string) $translation->id();

    // The entity cache may hold the old computed value.
    $this->entityTypeManager->getStorage($entityTypeId)->resetCache([$id]);

    if (!$this->trackingManager) {
      return;
    }
    $datasourceId = 'entity:' . $entityTypeId;
    foreach ($this->trackingManager->getIndexesForEntity($translation) as $index) {
      foreach ($index->getFieldsByDatasource($datasourceId) as $field) {
        if ($field->getPropertyPath() === 'district') {
          $index->trackItemsUpdated($datasourceId, [$id . ':' . $translation->language()->getId()]);
          break;
        }
      }
    }
  }

}
