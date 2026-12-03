<?php

declare(strict_types=1);

namespace Drupal\helfi_users_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\helfi_platform_config\DTO\ChangedAtFieldBundle;

/**
 * Opts the test 'page' bundle into the 'changed_at' field.
 *
 * The user content listings sort by 'changed_at' by default, so the field
 * must exist like it does on the sites.
 */
class ChangedAtFieldHooks {

  /**
   * Implements hook_helfi_changed_at_field_bundles().
   *
   * @return array<\Drupal\helfi_platform_config\DTO\ChangedAtFieldBundle>
   *   The entity type/bundle combinations to opt in.
   */
  #[Hook('helfi_changed_at_field_bundles')]
  public static function changedAtFieldBundles(): array {
    return [
      new ChangedAtFieldBundle('node', 'page'),
    ];
  }

}
