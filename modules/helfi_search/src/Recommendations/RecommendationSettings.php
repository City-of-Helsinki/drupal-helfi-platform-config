<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Recommendations;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\State\StateInterface;
use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_api_base\Environment\ProjectRoleEnum;

/**
 * Reads the editor's recommendation settings of an entity.
 *
 * The settings are stored in the `suggested_topics_reference` field of the
 * helfi_recommendations module. Only the raw field values are read, so this
 * class is the only place that knows about the old field.
 *
 * @todo Move the settings to a field owned by helfi_search before
 *   helfi_recommendations is removed.
 */
final readonly class RecommendationSettings {

  /**
   * The field type that holds the settings.
   */
  public const string FIELD_TYPE = 'suggested_topics_reference';

  /**
   * State key for the default visibility of the block.
   */
  public const string DEFAULT_SHOW_BLOCK_STATE = 'helfi_recommendations.suggested_topics_default_show_block';

  /**
   * News bundles only recommend other news from etusivu.
   */
  public const array NEWS_BUNDLES = ['news_article', 'news_item'];

  /**
   * Content types that can be recommended, keyed by entity type.
   *
   * @todo The embeddings index has no tpr_service documents yet, so
   *   recommendations limited to services are always empty.
   */
  public const array ALLOWED_CONTENT_TYPES = [
    'node' => ['news_article', 'news_item', 'page'],
    'tpr_service' => ['tpr_service'],
  ];

  public function __construct(
    private EnvironmentResolverInterface $environmentResolver,
    private StateInterface $state,
  ) {
  }

  /**
   * Whether the recommendations are shown on the entity.
   */
  public function showBlock(ContentEntityInterface $entity): bool {
    $values = $this->getValues($entity);

    // Entities without the settings field don't get recommendations.
    if ($values === NULL) {
      return FALSE;
    }

    foreach ($values as $value) {
      if (isset($value['show_block'])) {
        return (bool) $value['show_block'];
      }
    }

    // Default for entities that don't have a value saved yet.
    return (bool) $this->state->get(self::DEFAULT_SHOW_BLOCK_STATE, TRUE);
  }

  /**
   * Instances that the recommendations can come from.
   *
   * @return string[]
   *   The instance names.
   */
  public function instances(ContentEntityInterface $entity): array {
    if (self::isNews($entity)) {
      return [Project::ETUSIVU];
    }

    $allowed = $this->getCoreInstances();
    $selected = array_values(array_intersect($this->getOption($entity, 'instances'), $allowed));

    return $selected ?: $allowed;
  }

  /**
   * Content types that can be recommended.
   *
   * @return array<string, string[]>
   *   Bundles, keyed by entity type.
   */
  public function contentTypes(ContentEntityInterface $entity): array {
    if (self::isNews($entity)) {
      return ['node' => self::NEWS_BUNDLES];
    }

    $contentTypes = [];

    foreach ($this->getOption($entity, 'content_types') as $option) {
      [$entityType, $bundle] = explode('|', $option, 2) + [1 => ''];

      if (in_array($bundle, self::ALLOWED_CONTENT_TYPES[$entityType] ?? [], TRUE)) {
        $contentTypes[$entityType][] = $bundle;
      }
    }

    return $contentTypes ?: self::ALLOWED_CONTENT_TYPES;
  }

  /**
   * Whether the entity is news content.
   */
  private static function isNews(ContentEntityInterface $entity): bool {
    return $entity->getEntityTypeId() === 'node' && in_array($entity->bundle(), self::NEWS_BUNDLES, TRUE);
  }

  /**
   * Gets the names of core instances.
   *
   * @return string[]
   *   The instance names.
   */
  private function getCoreInstances(): array {
    $instances = [];

    foreach ($this->environmentResolver->getProjects() as $name => $project) {
      if ($project->hasRole(ProjectRoleEnum::Core)) {
        $instances[] = (string) $name;
      }
    }

    return $instances;
  }

  /**
   * Gets the enabled values of a multi-value option.
   *
   * @return string[]
   *   The enabled values.
   */
  private function getOption(ContentEntityInterface $entity, string $property): array {
    $options = [];

    foreach ($this->getValues($entity) ?? [] as $value) {
      if (!is_array($value[$property] ?? NULL)) {
        continue;
      }

      // Checkbox values: unchecked options are stored as 0.
      foreach ($value[$property] as $option) {
        if (is_string($option) && $option !== '') {
          $options[] = $option;
        }
      }
    }

    return $options;
  }

  /**
   * Gets the raw values of the settings fields.
   *
   * @return list<array<string, mixed>>|null
   *   The field item values, or NULL if the entity has no settings field.
   */
  private function getValues(ContentEntityInterface $entity): ?array {
    $fields = array_filter(
      $entity->getFieldDefinitions(),
      static fn (FieldDefinitionInterface $definition): bool => $definition->getType() === self::FIELD_TYPE,
    );

    if (!$fields) {
      return NULL;
    }

    $values = [];
    foreach (array_keys($fields) as $name) {
      foreach ($entity->get($name)->getValue() as $value) {
        $values[] = $value;
      }
    }

    return $values;
  }

}
