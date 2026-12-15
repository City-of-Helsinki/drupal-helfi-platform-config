<?php

/**
 * @file
 * Post update functions for the helfi_search module.
 */

declare(strict_types=1);

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helfi_search\Recommendations\LegacySettingsMigrator;

/**
 * UHF-14057: Copy the recommendation settings from helfi_recommendations.
 *
 * @param array<string, mixed> $sandbox
 *   The batch sandbox.
 */
function helfi_search_post_update_migrate_recommendation_settings(array &$sandbox): ?TranslatableMarkup {
  return \Drupal::service(LegacySettingsMigrator::class)->migrate($sandbox);
}
