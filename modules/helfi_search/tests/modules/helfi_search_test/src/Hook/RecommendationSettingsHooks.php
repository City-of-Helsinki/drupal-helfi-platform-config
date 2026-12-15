<?php

declare(strict_types=1);

namespace Drupal\helfi_search_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\helfi_search\Recommendations\DTO\RecommendationSettingsBundle;

/**
 * Opts test entities in to the recommendation settings.
 */
final class RecommendationSettingsHooks {

  /**
   * Implements hook_helfi_recommendation_settings_bundles().
   *
   * @return \Drupal\helfi_search\Recommendations\DTO\RecommendationSettingsBundle[]
   *   The bundles.
   */
  #[Hook('helfi_recommendation_settings_bundles')]
  public static function recommendationSettingsBundles(): array {
    return [
      new RecommendationSettingsBundle('entity_test_mulrevpub', 'entity_test_mulrevpub'),
      new RecommendationSettingsBundle('entity_test_mulrevpub', 'fixed', instances: ['etusivu'], contentTypes: ['node' => ['news_item']]),
    ];
  }

}
