<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Unit\Hook;

use Drupal\helfi_api_base\Environment\ActiveProjectRoles;
use Drupal\helfi_api_base\Environment\EnvironmentEnum;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_search\Hook\PlatformConfigHooks;
use Drupal\Tests\helfi_api_base\Traits\EnvironmentResolverTrait;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Tests the search permissions.
 */
#[Group('helfi_search')]
#[CoversClass(PlatformConfigHooks::class)]
class PlatformConfigHooksTest extends UnitTestCase {

  use EnvironmentResolverTrait;

  /**
   * Tests that similar content is only granted on core sites.
   *
   * @param string $project
   *   The active project.
   * @param string[] $expected
   *   The expected editor permissions.
   */
  #[TestWith([Project::LIIKENNE, ['view helfi_search similar content']], 'core site')]
  #[TestWith([Project::PAATOKSET, []], 'non-core site')]
  public function testGrantPermissions(string $project, array $expected): void {
    $permissions = $this->getSut($project)->grantPermissions();

    $this->assertSame($expected, $permissions['editor'] ?? []);
  }

  /**
   * Gets the hooks for the given site.
   */
  private function getSut(string $project): PlatformConfigHooks {
    return new PlatformConfigHooks(new ActiveProjectRoles($this->getEnvironmentResolver($project, EnvironmentEnum::Local)));
  }

}
