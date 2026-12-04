<?php

declare(strict_types=1);

namespace Drupal\helfi_base_content\Hook;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hook implementations for the 'field_hide_updated_date' field.
 */
class HideUpdatedDateHooks {

  /**
   * The field name.
   */
  public const string FIELD_NAME = 'field_hide_updated_date';

  /**
   * Implements hook_form_BASE_FORM_ID_alter() for node_form.
   *
   * Moves the 'Hide updated date' checkbox to the meta information group in
   * the node form sidebar. The group itself is created by the HDBT Admin
   * theme. If the group does not exist, the field is rendered in its
   * original place.
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $formState
   *   The form state.
   */
  #[Hook('form_node_form_alter')]
  public function nodeFormAlter(array &$form, FormStateInterface $formState): void {
    if (!isset($form[self::FIELD_NAME])) {
      return;
    }
    $form[self::FIELD_NAME]['#group'] = 'admin_metainformation';
    $form['#after_build'][] = [self::class, 'afterBuild'];
  }

  /**
   * After build callback to place the field right above the metatags field.
   *
   * The entity form display sets the widget weights while the form is being
   * built, which overrides any weight set in hook_form_alter().
   *
   * @param array<string, mixed> $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $formState
   *   The form state.
   *
   * @return array<string, mixed>
   *   The form.
   */
  public static function afterBuild(array $form, FormStateInterface $formState): array {
    if (isset($form[self::FIELD_NAME], $form['field_metatags']['#weight'])) {
      $form[self::FIELD_NAME]['#weight'] = $form['field_metatags']['#weight'] - 0.5;
    }
    return $form;
  }

}
