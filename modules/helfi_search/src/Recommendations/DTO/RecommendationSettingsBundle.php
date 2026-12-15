<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Recommendations\DTO;

/**
 * An entity type and bundle that has recommendation settings.
 *
 * Modules opt their bundles in to the recommendation settings field by
 * implementing hook_helfi_recommendation_settings_bundles().
 *
 * @code
 * #[Hook('helfi_recommendation_settings_bundles')]
 * public static function recommendationSettingsBundles(): array {
 *   return [
 *     new RecommendationSettingsBundle('node', 'page'),
 *     new RecommendationSettingsBundle(
 *       'node',
 *       'news_item',
 *       instances: ['etusivu'],
 *       contentTypes: ['node' => ['news_item']],
 *     ),
 *   ];
 * }
 * @endcode
 *
 * @see \Drupal\helfi_search\Hook\RecommendationSettingsHooks
 */
final readonly class RecommendationSettingsBundle {

  /**
   * Constructs a new instance.
   *
   * @param string $entityType
   *   The entity type.
   * @param string $bundle
   *   The bundle.
   * @param list<string>|null $instances
   *   Instances that the recommendations always come from, or NULL to let
   *   editors choose.
   * @param array<string, list<string>>|null $contentTypes
   *   Bundles, keyed by entity type, that are always recommended, or NULL to
   *   let editors choose.
   * @param int|null $recommendedForDays
   *   Content of this bundle is recommended this many days after it was
   *   published, or NULL to recommend it regardless of its age.
   * @param bool $showPublishDate
   *   Whether recommended content of this bundle shows its publish date.
   * @param string|\Stringable|null $label
   *   Label of the bundle in the content type options, or NULL to use the
   *   bundle label. Set this when the bundle may not exist on every instance.
   */
  public function __construct(
    public string $entityType,
    public string $bundle,
    public ?array $instances = NULL,
    public ?array $contentTypes = NULL,
    public ?int $recommendedForDays = NULL,
    public bool $showPublishDate = FALSE,
    public string|\Stringable|null $label = NULL,
  ) {
  }

}
