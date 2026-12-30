<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\helfi_api_base\Environment\ActiveProjectRoles;
use Drupal\helfi_api_base\Environment\ProjectRoleEnum;

/**
 * Hook implementations.
 */
final class PlatformConfigHooks {

  public function __construct(
    private readonly ActiveProjectRoles $projectRoles,
  ) {
  }

  /**
   * Implements hook_platform_config_grant_permissions().
   *
   * @return array<string, string[]>
   *   Permissions to grant, keyed by role ID.
   */
  #[Hook('platform_config_grant_permissions')]
  public function grantPermissions(): array {
    $permissions = [
      'admin' => [
        'administer helfi_search',
      ],
    ];

    // Similar content is only released on core sites.
    if ($this->projectRoles->hasRole(ProjectRoleEnum::Core)) {
      $permissions['admin'][] = 'view helfi_search similar content';
      $permissions['editor'][] = 'view helfi_search similar content';
    }

    return $permissions;
  }

}
