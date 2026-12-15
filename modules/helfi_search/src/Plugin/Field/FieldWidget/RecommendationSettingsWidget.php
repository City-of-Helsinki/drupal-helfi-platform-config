<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Plugin\Field\FieldWidget;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helfi_search\Recommendations\RecommendationSettings;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Edits the recommendation settings of an entity.
 */
#[FieldWidget(
  id: 'helfi_recommendation_settings',
  label: new TranslatableMarkup('Recommendation settings'),
  field_types: ['helfi_recommendation_settings'],
)]
final class RecommendationSettingsWidget extends WidgetBase {

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, mixed> $settings
   * @phpstan-param array<string, mixed> $third_party_settings
   */
  public function __construct(
    $plugin_id,
    $plugin_definition,
    FieldDefinitionInterface $field_definition,
    array $settings,
    array $third_party_settings,
    protected readonly RecommendationSettings $recommendationSettings,
  ) {
    parent::__construct($plugin_id, $plugin_definition, $field_definition, $settings, $third_party_settings);
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, mixed> $configuration
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): self {
    return new self(
      $plugin_id,
      $plugin_definition,
      $configuration['field_definition'],
      $configuration['settings'],
      $configuration['third_party_settings'],
      $container->get(RecommendationSettings::class),
    );
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $items
   * @phpstan-param array<string, mixed> $element
   * @phpstan-param array<string, mixed> $form
   * @phpstan-return array<string, mixed>
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state): array {
    $entity = $items->getEntity();
    assert($entity instanceof ContentEntityInterface);

    $value = $items[$delta]?->getValue() ?? [];
    $bundle = $this->recommendationSettings->getBundle($entity->getEntityTypeId(), $entity->bundle());
    $context = ['context' => 'Helfi search recommendations'];

    $element += [
      '#type' => 'details',
      '#title' => new TranslatableMarkup('Automatically recommended content', options: $context),
    ];

    $element['show_in_recommendations'] = [
      '#type' => 'checkbox',
      '#title' => new TranslatableMarkup('Show this page in recommendations for other pages', options: $context),
      '#default_value' => $value['show_in_recommendations'] ?? TRUE,
    ];

    $element['show_block'] = [
      '#type' => 'checkbox',
      '#title' => new TranslatableMarkup('Show automatically recommended content on this page', options: $context),
      '#default_value' => $value['show_block'] ?? $this->recommendationSettings->defaultShowBlock(),
    ];

    $element['instances'] = [
      '#type' => 'checkboxes',
      '#title' => new TranslatableMarkup('Instances to show recommendations from', options: $context),
      '#description' => new TranslatableMarkup('Select the instances that should be used for recommendations. If no instances are selected, recommendations will be shown from all instances.', options: $context),
      '#options' => $this->recommendationSettings->instanceOptions(),
      '#default_value' => $value['instances'] ?? [],
      // The bundle can fix the instances.
      '#access' => $bundle?->instances === NULL,
    ];

    $contentTypeOptions = $this->contentTypeOptions();
    $stored = $value['content_types'] ?? [];

    $element['content_types'] = [
      '#type' => 'checkboxes',
      '#title' => new TranslatableMarkup('Allowed content types for recommendations', options: $context),
      '#description' => new TranslatableMarkup('Select the content types that should be used for recommendations. If no content types are selected, recommendations will be shown from all content types.', options: $context),
      '#options' => array_map(static fn (array $option) => $option['label'], $contentTypeOptions),
      '#default_value' => array_keys(array_filter(
        $contentTypeOptions,
        static fn (array $option): bool => in_array($option['bundle'], $stored[$option['entity_type']] ?? [], TRUE),
      )),
      // The bundle can fix the content types.
      '#access' => $bundle?->contentTypes === NULL,
    ];

    return $element;
  }

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<int|string, mixed> $values
   * @phpstan-param array<string, mixed> $form
   * @phpstan-return array<int|string, mixed>
   */
  public function massageFormValues(array $values, array $form, FormStateInterface $form_state): array {
    $contentTypeOptions = $this->contentTypeOptions();

    foreach ($values as &$value) {
      $value['show_in_recommendations'] = (bool) ($value['show_in_recommendations'] ?? FALSE);
      $value['show_block'] = (bool) ($value['show_block'] ?? FALSE);

      $value['instances'] = self::checkedOptions($value['instances'] ?? []);

      // Store the content types as bundles, keyed by entity type.
      $contentTypes = [];
      foreach (self::checkedOptions($value['content_types'] ?? []) as $key) {
        if ($option = $contentTypeOptions[$key] ?? NULL) {
          $contentTypes[$option['entity_type']][] = $option['bundle'];
        }
      }
      $value['content_types'] = $contentTypes;
    }

    return $values;
  }

  /**
   * Gets the content type options, keyed by checkbox key.
   *
   * A checkbox needs a single key, so the key combines the entity type and
   * the bundle. The key is only used to look the option up from this list.
   *
   * @return array<string, array{entity_type: string, bundle: string, label: string|\Stringable}>
   *   The options.
   */
  private function contentTypeOptions(): array {
    $options = [];

    foreach ($this->recommendationSettings->contentTypeOptions() as $entityType => $labels) {
      foreach ($labels as $bundle => $label) {
        $options[$entityType . ':' . $bundle] = [
          'entity_type' => (string) $entityType,
          'bundle' => (string) $bundle,
          'label' => $label,
        ];
      }
    }

    return $options;
  }

  /**
   * Gets the checked options of a checkboxes element.
   *
   * @param array<mixed> $options
   *   The submitted value. Unchecked options are 0.
   *
   * @return string[]
   *   The checked options.
   */
  private static function checkedOptions(array $options): array {
    return array_values(array_filter($options, static fn (mixed $option): bool => is_string($option) && $option !== ''));
  }

}
