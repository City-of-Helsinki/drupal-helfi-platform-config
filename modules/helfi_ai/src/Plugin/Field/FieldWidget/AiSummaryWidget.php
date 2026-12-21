<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Plugin\Field\FieldWidget;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Access\CsrfRequestHeaderAccessCheck;
use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\ReplaceCommand;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\Attribute\FieldWidget;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\helfi_ai\Ajax\SummaryStreamCommand;
use Drupal\helfi_ai\PreviewEntityBuilder;
use Drupal\helfi_ai\Service\TextServicesGenerator;
use Drupal\helfi_api_base\Environment\ActiveProjectRoles;
use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_api_base\Environment\ProjectRoleEnum;

/**
 * Widget for the AI summary field.
 */
#[FieldWidget(
  id: 'ai_summary',
  label: new TranslatableMarkup('AI Summary'),
  field_types: ['text_long'],
)]
final class AiSummaryWidget extends WidgetBase implements ContainerFactoryPluginInterface {

  /**
   * Text format used for AI summary content.
   */
  private const string TEXT_FORMAT = 'minimal';

  /**
   * Entity bundles, where AI summary is available.
   */
  private const array BUNDLES = [
    'node' => ['news_item', 'news_article', 'page'],
  ];

  /**
   * The constructor.
   *
   * @phpstan-param array<mixed> $settings
   * @phpstan-param array<mixed> $third_party_settings
   */
  public function __construct(
    string $plugin_id,
    mixed $plugin_definition,
    FieldDefinitionInterface $field_definition,
    array $settings,
    array $third_party_settings,
    protected readonly AccountProxyInterface $currentUser,
    protected readonly ActiveProjectRoles $projectRoles,
    protected readonly EnvironmentResolverInterface $environmentResolver,
  ) {
    parent::__construct($plugin_id, $plugin_definition, $field_definition, $settings, $third_party_settings);
  }

  /**
   * {@inheritdoc}
   */
  public static function isApplicable(FieldDefinitionInterface $field_definition): bool {
    return $field_definition->getName() === 'ai_summary';
  }

  /**
   * Reads the submitted summary value and sets it on the field.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $items
   *   The field values.
   * @param array<string, mixed> $form
   *   The form structure.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current form state.
   */
  public function extractFormValues(FieldItemListInterface $items, array $form, FormStateInterface $form_state): void {
    $field_name = $this->fieldDefinition->getName();
    $value = $form_state->getValue([$field_name, 0, 'ajax_wrapper', 'summary', 'value']);
    // Set the value only when submitted.
    if (is_array($value) && array_key_exists('value', $value)) {
      $items->setValue([
        [
          'value' => (string) $value['value'],
          'format' => self::TEXT_FORMAT,
        ],
      ]);
    }
  }

  /**
   * Checks if the widget should be visible.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity being edited.
   *
   * @return bool
   *   TRUE if the widget should be shown.
   */
  private function isVisible(EntityInterface $entity): bool {
    if (!$this->currentUser->hasPermission('use helfi ai summary')) {
      return FALSE;
    }
    if (!in_array($entity->bundle(), self::BUNDLES[$entity->getEntityTypeId()] ?? [], TRUE)) {
      return FALSE;
    }
    return $this->projectRoles->hasRole(ProjectRoleEnum::Core) ||
      $this->environmentResolver->getActiveProject()->getName() === Project::PAATOKSET;
  }

  /**
   * Builds the widget form element for a single field delta.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface<\Drupal\Core\Field\FieldItemInterface> $items
   *   The field values.
   * @param int $delta
   *   The current delta.
   * @param array<string, mixed> $element
   *   The base element.
   * @param array<string, mixed> $form
   *   The parent form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current form state.
   *
   * @return array<string, mixed>
   *   The rendered form element.
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state): array {
    // Hide the widget when the AI summary feature is disabled.
    if (!$this->isVisible($items->getEntity())) {
      $element['#access'] = FALSE;
      return $element;
    }

    $field_name = $items->getFieldDefinition()->getName();
    $wrapper_id = 'ai-summary-' . str_replace('_', '-', $field_name) . '-' . $delta;
    $saved_value = (string) ($items[$delta]->value ?? '');

    $element['ajax_wrapper'] = [
      '#type' => 'container',
      '#attributes' => ['id' => $wrapper_id],
      '#weight' => 0,
      'description' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => $this->t('AI generates a summary of the page content as a short list of bullet points. Review the summary and edit it if needed. Keep the bullet points.', options: ['context' => 'Helfi AI']),
        '#attributes' => [
          'class' => $saved_value === ''
            ? ['description', 'form-item__description']
            : ['description', 'form-item__description', 'is-hidden'],
          'data-ai-summary-description' => 'empty',
        ],
        '#weight' => 100,
      ],
      'regenerate_description' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => $this->t('Generate a new AI summary. It will replace the previous summary.', options: ['context' => 'Helfi AI']),
        '#attributes' => [
          'class' => $saved_value === ''
            ? ['description', 'form-item__description', 'is-hidden']
            : ['description', 'form-item__description'],
          'data-ai-summary-description' => 'filled',
        ],
        '#weight' => 101,
      ],
      'field_label' => [
        '#type' => 'html_tag',
        '#tag' => 'label',
        '#value' => $this->t('AI summary', options: ['context' => 'Helfi AI']),
        '#attributes' => ['class' => ['form-item__label']],
        '#weight' => -10,
      ],
      'generate' => $this->generateButton($saved_value !== '', $field_name, $delta, $wrapper_id),
      'remove' => [
        '#type' => 'html_tag',
        '#tag' => 'button',
        '#value' => $this->t('Remove', options: ['context' => 'Helfi AI']),
        '#attributes' => [
          'type' => 'button',
          'class' => $saved_value === ''
            ? ['button', 'button--danger', 'is-hidden']
            : ['button', 'button--danger'],
          'data-ai-summary-remove' => '',
        ],
        '#weight' => 51,
      ],
      'summary' => [
        '#type' => 'container',
        '#attributes' => [
          'class' => $saved_value === '' ? ['hidden'] : [],
          'data-ai-summary-editor' => '',
        ],
        '#weight' => 0,
        'value' => [
          '#type' => 'text_format',
          '#title' => $this->t('AI summary', options: ['context' => 'Helfi AI']),
          '#title_display' => 'invisible',
          '#default_value' => $saved_value,
          '#format' => self::TEXT_FORMAT,
          '#allowed_formats' => [self::TEXT_FORMAT],
          '#rows' => 6,
          '#weight' => 0,
          '#after_build' => [[self::class, 'removeFormatHelp']],
        ],
      ],
    ];

    return $element;
  }

  /**
   * Builds the Generate / Regenerate AJAX button.
   *
   * @param bool $has_value
   *   Whether the field already holds a summary.
   * @param string $field_name
   *   Machine name of the field.
   * @param int $delta
   *   Field delta.
   * @param string $wrapper_id
   *   HTML id of the AJAX wrapper element.
   *
   * @return array<string, mixed>
   *   Render array for the button.
   */
  private function generateButton(bool $has_value, string $field_name, int $delta, string $wrapper_id): array {
    $generate = $this->t('Generate AI summary', options: ['context' => 'Helfi AI']);
    $regenerate = $this->t('Regenerate AI summary', options: ['context' => 'Helfi AI']);
    $confirm = $this->t('Regenerating replaces the current AI summary, including any manual changes. Continue?', options: ['context' => 'Helfi AI']);

    $button = [
      '#type' => 'button',
      '#value' => $has_value ? $regenerate : $generate,
      '#attributes' => [
        'data-ai-summary-label-generate' => $generate,
        'data-ai-summary-label-regenerate' => $regenerate,
        'data-ai-summary-regenerate-confirm' => $confirm,
      ],
      '#name' => 'ai_summary_generate_' . $field_name . '_' . $delta,
      '#weight' => 50,
      '#ajax' => [
        'callback' => [self::class, 'ajaxCallback'],
        'wrapper' => $wrapper_id,
        'event' => 'click',
        'progress' => [
          'type' => 'throbber',
          'message' => $this->t('Generating summary…', options: ['context' => 'Helfi AI']),
        ],
      ],
    ];

    $button['#attached']['library'][] = 'helfi_ai/ai_summary';
    if ($has_value) {
      $button['#attributes']['data-ai-summary-confirm'] = $confirm;
    }

    return $button;
  }

  /**
   * Strips the text format help link from the element.
   *
   * @param array<string, mixed> $element
   *   The processed text_format element.
   * @param \Drupal\Core\Form\FormStateInterface $_form_state
   *   The current form state.
   *
   * @return array<string, mixed>
   *   The element with the help link removed.
   */
  public static function removeFormatHelp(array $element, FormStateInterface $_form_state): array {
    unset($element['format']['help']);
    return $element;
  }

  /**
   * Starts streaming a summary of the live form state into the field.
   *
   * @param array<string, mixed> $form
   *   The form structure.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current form state.
   *
   * @return \Drupal\Core\Ajax\AjaxResponse
   *   Response starting the summary stream, or showing an error.
   *
   * @param-out array<mixed> $form
   */
  public static function ajaxCallback(array &$form, FormStateInterface $form_state): AjaxResponse {
    $trigger = $form_state->getTriggeringElement();
    // Slice off the button key to reach the wrapper.
    $parents = array_slice($trigger['#array_parents'] ?? [], 0, -1);
    $wrapper = NestedArray::getValue($form, $parents);
    $wrapper_id = $wrapper['#attributes']['id'] ?? '';

    $entity = PreviewEntityBuilder::fromFormState($form, $form_state);
    $text = $entity ? \Drupal::service(TextServicesGenerator::class)->summaryInput($entity) : NULL;

    if ($entity && $text !== NULL) {
      return (new AjaxResponse())->addCommand(new SummaryStreamCommand(
        $wrapper_id,
        $text,
        $entity->language()->getId(),
        Url::fromRoute('helfi_ai.summary_stream')->toString(),
        \Drupal::csrfToken()->get(CsrfRequestHeaderAccessCheck::TOKEN_KEY),
      ));
    }

    // Show an inline error when there is nothing to summarize.
    $wrapper['error'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#value' => new TranslatableMarkup('Could not complete the AI request. Please try again.', [], ['context' => 'Helfi AI']),
      '#attributes' => ['class' => ['messages', 'messages--error']],
      '#weight' => -20,
    ];

    return (new AjaxResponse())->addCommand(
      new ReplaceCommand('#' . $wrapper_id, $wrapper),
    );
  }

}
