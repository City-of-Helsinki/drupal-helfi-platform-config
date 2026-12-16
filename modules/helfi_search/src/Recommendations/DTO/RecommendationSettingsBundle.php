<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Recommendations\DTO;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * An entity type and bundle that has recommendation settings.
 *
 * Built from the 'helfi_search.recommendation_bundles' service parameter.
 *
 * @phpstan-type BundleSettings array{
 *   entity_type: string,
 *   bundle: string,
 *   instances?: list<string>,
 *   content_types?: array<string, list<string>>,
 *   recommended_for_days?: int,
 *   show_publish_date?: bool,
 * }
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
   */
  public function __construct(
    public string $entityType,
    public string $bundle,
    public ?array $instances = NULL,
    public ?array $contentTypes = NULL,
    public ?int $recommendedForDays = NULL,
    public bool $showPublishDate = FALSE,
  ) {
  }

  /**
   * Creates an instance from a service parameter item.
   *
   * @param BundleSettings $settings
   *   The settings.
   */
  public static function fromArray(array $settings): self {
    return new self(
      entityType: $settings['entity_type'],
      bundle: $settings['bundle'],
      instances: $settings['instances'] ?? NULL,
      contentTypes: $settings['content_types'] ?? NULL,
      recommendedForDays: $settings['recommended_for_days'] ?? NULL,
      showPublishDate: $settings['show_publish_date'] ?? FALSE,
    );
  }

  /**
   * Gets the label of the bundle.
   */
  public function getLabel(): ?TranslatableMarkup {
    return match ($this->entityType) {
      'tpr_service' => new TranslatableMarkup('Service', options: ['context' => 'Helfi search recommendations']),
      default => NULL,
    };
  }

}
