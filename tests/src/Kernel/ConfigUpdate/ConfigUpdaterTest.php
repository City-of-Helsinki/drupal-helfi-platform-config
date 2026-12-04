<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_platform_config\Tests\Kernel\ConfigUpdate;

use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\helfi_platform_config\ConfigUpdate\ConfigUpdater;
use Drupal\helfi_platform_config\Drush\Commands\ConfigUpdaterCommands;
use Drupal\Tests\helfi_platform_config\Kernel\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use Drush\Commands\DrushCommands;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests ConfigUpdater.
 */
#[Group('helfi_platform_config')]
class ConfigUpdaterTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'field',
    'text',
    'user',
    'helfi_user_roles',
    'csp',
    'entity_reference_revisions',
    'language',
    'content_translation',
    'locale',
    'node',
    'paragraphs',
    'paragraphs_library',
    'external_entities',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp() : void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installConfig([
      'user',
      'helfi_user_roles',
      'csp',
      'locale',
      'language',
      'content_translation',
    ]);
    // Create a new user to make sure we don't accidentally get all
    // permissions later due to user being uid 1.
    $this->createUser();
  }

  /**
   * Resets the installed config.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account.
   */
  private function resetConfig(UserInterface $account): void {
    // Remove role and make sure it's granted again by ConfigUpdater::update().
    Role::load(Role::AUTHENTICATED_ID)->revokePermission('access content')->save();
    $this->assertFalse($account->hasPermission('access content'));

    $this->config('system.site')->set('name', 'Test')->save();
    $this->assertEquals('Test', $this->config('system.site')->get('name'));
  }

  /**
   * Make sure config matches the expected.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account.
   */
  private function assertConfig(UserInterface $account) : void {
    // Make sure config is installed and permissions are granted.
    $this->assertEquals('City of Helsinki', $this->config('system.site')->get('name'));
    $this->assertTrue($account->hasPermission('access content'));
  }

  /**
   * Tests installation config updater update process.
   */
  public function testUpdate() : void {
    $account = $this->createUser();

    // Make sure user has no access to content.
    $this->assertFalse($account->hasPermission('access content'));
    $this->assertEquals('', $this->config('system.site')->get('name'));

    /** @var \Drupal\Core\Extension\ModuleInstallerInterface $installer */
    $installer = $this->container->get(ModuleInstallerInterface::class);
    $installer->install(['helfi_platform_config_update_test']);

    $this->assertConfig($account);

    // Reset config and update it using ConfigUpdater::update().
    $this->resetConfig($account);

    /** @var \Drupal\helfi_platform_config\ConfigUpdate\ConfigUpdater $sut */
    $sut = $this->container->get(ConfigUpdater::class);
    $sut->update('helfi_platform_config_update_test');
    $this->assertConfig($account);

    // Run drush command to make sure it doesn't die to anything.
    $drush = ConfigUpdaterCommands::create($this->container);
    $this->assertEquals(DrushCommands::EXIT_SUCCESS, $drush->update());
    $this->assertConfig($account);
    // Update individual module.
    $this->assertEquals(DrushCommands::EXIT_SUCCESS, $drush->update('helfi_platform_config_update_test'));
  }

  /**
   * Tests that permissions for roles that don't exist are skipped.
   */
  public function testUpdatePermissionsSkipsMissingRoles() : void {
    $this->assertNull(Role::load('missing_role'));

    /** @var \Drupal\helfi_platform_config\ConfigUpdate\ConfigUpdater $sut */
    $sut = $this->container->get(ConfigUpdater::class);
    $sut->updatePermissions([
      'missing_role' => ['access content'],
      'admin' => ['access content'],
    ]);

    $this->assertNull(Role::load('missing_role'), 'The missing role is not created.');
    $this->assertTrue(Role::load('admin')->hasPermission('access content'), 'Roles listed after a missing role are still updated.');
  }

}
