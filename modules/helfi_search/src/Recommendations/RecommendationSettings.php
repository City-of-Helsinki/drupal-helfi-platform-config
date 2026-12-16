<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Recommendations;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\State\StateInterface;
use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Drupal\helfi_api_base\Environment\ProjectRoleEnum;
use Drupal\helfi_search\Recommendations\DTO\RecommendationSettingsBundle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads the editor's recommendation settings of an entity.
 *
 * @see \Drupal\helfi_search\Plugin\Field\FieldType\RecommendationSettingsItem
 * @see \Drupal\helfi_search\Hook\RecommendationSettingsHooks
 *
 * @phpstan-import-type BundleSettings from \Drupal\helfi_search\Recommendations\DTO\RecommendationSettingsBundle
 */
final readonly class RecommendationSettings {

  /**
   * The field that holds the settings.
   */
  public const string FIELD_NAME = 'recommendation_settings';

  /**
   * The bundles that have recommendation settings.
   *
   * @var \Drupal\helfi_search\Recommendations\DTO\RecommendationSettingsBundle[]
   */
  private array $bundles;

  /**
   * Constructs a new instance.
   *
   * @phpstan-param list<BundleSettings> $bundles
   */
  public function __construct(
    private EnvironmentResolverInterface $environmentResolver,
    private StateInterface $state,
    private EntityTypeBundleInfoInterface $bundleInfo,
    #[Autowire(param: 'helfi_search.recommendation_bundles')]
    array $bundles = [],
  ) {
    $this->bundles = array_map(RecommendationSettingsBundle::fromArray(...), $bundles);
  }

  /**
   * Gets the bundles that have recommendation settings.
   *
   * @return \Drupal\helfi_search\Recommendations\DTO\RecommendationSettingsBundle[]
   *   The bundles.
   */
  public function getBundles(): array {
    return $this->bundles;
  }

  /**
   * Gets the settings of a bundle.
   *
   * @return \Drupal\helfi_search\Recommendations\DTO\RecommendationSettingsBundle|null
   *   The settings object, or NULL if the bundle has no settings.
   */
  public function getBundle(string $entityTypeId, string $bundle): ?RecommendationSettingsBundle {
    return array_find($this->getBundles(), fn($configured) => $configured->entityType === $entityTypeId && $configured->bundle === $bundle);
  }

  /**
   * Whether the recommendations are shown on the entity.
   */
  public function showBlock(ContentEntityInterface $entity): bool {
    // Entities without the settings field don't get recommendations.
    if (!$entity->hasField(self::FIELD_NAME)) {
      return FALSE;
    }

    $value = $this->getValue($entity)['show_block'] ?? NULL;

    return $value !== NULL ? (bool) $value : $this->defaultShowBlock();
  }

  /**
   * Whether the recommendations are shown on entities without a saved value.
   */
  public function defaultShowBlock(): bool {
    return (bool) $this->state->get('helfi_search.recommendations_default_show_block', TRUE);
  }

  /**
   * Instances that the recommendations can come from.
   *
   * @return string[]
   *   The instance names.
   */
  public function instances(ContentEntityInterface $entity): array {
    // Bundle configuration can fix allowed instances.
    $fixed = $this->getBundle($entity->getEntityTypeId(), $entity->bundle())?->instances;
    if ($fixed !== NULL) {
      return $fixed;
    }

    $allowed = array_keys($this->instanceOptions());
    $stored = $this->getValue($entity)['instances'] ?? [];
    $selected = is_array($stored) ? array_values(array_intersect(array_filter($stored, is_string(...)), $allowed)) : [];

    return $selected ?: $allowed;
  }

  /**
   * Content types that can be recommended.
   *
   * @return array<string, string[]>
   *   Bundles, keyed by entity type.
   */
  public function contentTypes(ContentEntityInterface $entity): array {
    $fixed = $this->getBundle($entity->getEntityTypeId(), $entity->bundle())?->contentTypes;
    if ($fixed !== NULL) {
      return $fixed;
    }

    $allowed = $this->allowedContentTypes();
    $stored = $this->getValue($entity)['content_types'] ?? [];
    $contentTypes = [];

    foreach (is_array($stored) ? $stored : [] as $entityType => $bundles) {
      $selected = is_array($bundles) ? array_values(array_intersect($allowed[$entityType] ?? [], $bundles)) : [];

      if ($selected) {
        $contentTypes[$entityType] = $selected;
      }
    }

    return $contentTypes ?: $allowed;
  }

  /**
   * Gets the instances that can be selected.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Labels of core instances, keyed by the instance name.
   */
  public function instanceOptions(): array {
    $options = [];

    foreach ($this->environmentResolver->getProjects() as $name => $project) {
      if ($project->hasRole(ProjectRoleEnum::Core)) {
        $options[(string) $name] = $project->label();
      }
    }

    return $options;
  }

  /**
   * Content types that can be recommended.
   *
   * These are the bundles that have recommendation settings.
   *
   * @return array<string, string[]>
   *   Bundles, keyed by entity type.
   */
  public function allowedContentTypes(): array {
    $contentTypes = [];

    foreach ($this->getBundles() as $bundle) {
      $contentTypes[$bundle->entityType][] = $bundle->bundle;
    }

    return $contentTypes;
  }

  /**
   * Gets the content types that can be selected.
   *
   * @return array<string, array<string, string|\Stringable>>
   *   Bundle labels, keyed by entity type and bundle.
   */
  public function contentTypeOptions(): array {
    $options = [];

    foreach ($this->getBundles() as $bundle) {
      $info = $this->bundleInfo->getBundleInfo($bundle->entityType);
      $options[$bundle->entityType][$bundle->bundle] = $bundle->getLabel() ?? $info[$bundle->bundle]['label'] ?? $bundle->bundle;
    }

    return $options;
  }

  /**
   * Gets the stored settings.
   *
   * @return array<string, mixed>
   *   The field item value, or an empty array.
   */
  private function getValue(ContentEntityInterface $entity): array {
    if (!$entity->hasField(self::FIELD_NAME)) {
      return [];
    }

    return $entity->get(self::FIELD_NAME)->first()?->getValue() ?? [];
  }

}
