<?php

/**
 * @file
 * Post update functions for the helfi_search module.
 */

declare(strict_types=1);

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * UHF-14057: Uninstall the helfi_recommendations module.
 *
 * @phpstan-param array<string, mixed> $sandbox
 */
function helfi_search_post_update_uninstall_helfi_recommendations(array &$sandbox): ?TranslatableMarkup {
  if (!\Drupal::moduleHandler()->moduleExists('helfi_recommendations')) {
    return NULL;
  }

  $storage = \Drupal::entityTypeManager()->getStorage('suggested_topics');

  if (!isset($sandbox['total'])) {
    $sandbox['total'] = (int) $storage->getQuery()
      ->accessCheck(FALSE)
      ->count()
      ->execute();
    $sandbox['deleted'] = 0;
  }

  $ids = $storage->getQuery()
    ->accessCheck(FALSE)
    ->range(0, 200)
    ->execute();

  if ($ids) {
    $storage->delete($storage->loadMultiple($ids));
    $storage->resetCache();
    $sandbox['deleted'] += count($ids);
    $sandbox['#finished'] = min(0.99, $sandbox['deleted'] / max(1, $sandbox['total']));
    return NULL;
  }

  \Drupal::service('module_installer')->uninstall(['helfi_recommendations']);
  $sandbox['#finished'] = 1;

  return new TranslatableMarkup('Deleted @count suggested topics and uninstalled helfi_recommendations.', [
    '@count' => $sandbox['deleted'],
  ]);
}

/**
 * UHF-14057: Uninstall the helfi_recommendations module.
 *
 * @phpstan-param array<string, mixed> $sandbox
 */
function helfi_search_post_update_uninstall_helfi_recommendations(array &$sandbox): ?TranslatableMarkup {
  if (!\Drupal::moduleHandler()->moduleExists('helfi_recommendations')) {
    return NULL;
  }

  $storage = \Drupal::entityTypeManager()->getStorage('suggested_topics');

  if (!isset($sandbox['total'])) {
    $sandbox['total'] = (int) $storage->getQuery()
      ->accessCheck(FALSE)
      ->count()
      ->execute();
    $sandbox['deleted'] = 0;
  }

  $ids = $storage->getQuery()
    ->accessCheck(FALSE)
    ->range(0, 200)
    ->execute();

  if ($ids) {
    $storage->delete($storage->loadMultiple($ids));
    $storage->resetCache();
    $sandbox['deleted'] += count($ids);
    $sandbox['#finished'] = min(0.99, $sandbox['deleted'] / max(1, $sandbox['total']));
    return NULL;
  }

  \Drupal::service('module_installer')->uninstall(['helfi_recommendations']);
  $sandbox['#finished'] = 1;

  return new TranslatableMarkup('Deleted @count suggested topics and uninstalled helfi_recommendations.', [
    '@count' => $sandbox['deleted'],
  ]);
}
