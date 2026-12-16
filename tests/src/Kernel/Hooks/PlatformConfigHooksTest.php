<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_platform_config\Kernel\Hooks;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\helfi_platform_config\ClearSiteData;
use Drupal\helfi_platform_config\ConfigUpdate\ConfigUpdaterInterface;
use Drupal\helfi_platform_config\ConfigUpdate\ParagraphTypeUpdater;
use Drupal\helfi_platform_config\Hook\PlatformConfigHooks;
use Drupal\KernelTests\KernelTestBase;
use Drupal\locale\LocaleConfigManager;

/**
 * Tests hook implementations.
 */
final class PlatformConfigHooksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'locale',
    'language',
    'system',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp() : void {
    parent::setUp();
    $this->installConfig(['locale', 'language']);
  }

  /**
   * Tests modules installed hook.
   */
  public function testModulesInstalledUpdatesEverything(): void {
    // Tests that permissions and paragraph targets are updated
    // when modules are installed.
    $moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $configUpdater = $this->createMock(ConfigUpdaterInterface::class);
    $paragraphTypeUpdater = $this->createMock(ParagraphTypeUpdater::class);
    $clearSiteData = $this->createMock(ClearSiteData::class);
    $localeConfigManager = $this->createMock(LocaleConfigManager::class);
    $localeConfigManager->expects($this->once())
      ->method('updateDefaultConfigLangcodes');

    $modules = ['module_a', 'module_b'];
    $expectedPermissions = [['access content', 'administer nodes'], []];

    $moduleHandler->method('moduleExists')
      ->with('locale')
      ->willReturn(TRUE);

    $moduleHandler->expects($this->exactly(2))
      ->method('invoke')
      ->willReturnCallback(
        static function (string $module) {
          return $module === 'module_a'
            ? ['access content', 'administer nodes']
            : [];
        }
      );

    $configUpdater->expects($this->exactly(2))
      ->method('updatePermissions')
      ->willReturnCallback(
        static function (array $permissions) use (&$receivedPermissions): void {
          $receivedPermissions[] = $permissions;
        }
      );

    $paragraphTypeUpdater->expects($this->once())
      ->method('updateParagraphTargetTypes');

    $sut = new PlatformConfigHooks(
      $moduleHandler,
      $configUpdater,
      $paragraphTypeUpdater,
      $clearSiteData,
      $localeConfigManager,
    );
    $sut->modulesInstalled($modules, FALSE);

    $this->assertSame($expectedPermissions, $receivedPermissions);
  }

  /**
   * Tests hook_page_attachments() behavior depending on raven module existence.
   *
   * @dataProvider pageAttachmentsProvider
   */
  public function testPageAttachments(bool $ravenExists, array $expectedLibraries): void {
    $moduleHandler = $this->createMock(ModuleHandlerInterface::class);
    $configUpdater = $this->createMock(ConfigUpdaterInterface::class);
    $paragraphTypeUpdater = $this->createMock(ParagraphTypeUpdater::class);
    $clearSiteData = $this->createMock(ClearSiteData::class);

    $moduleHandler->expects($this->once())
      ->method('moduleExists')
      ->with('raven')
      ->willReturn($ravenExists);

    $sut = new PlatformConfigHooks(
      $moduleHandler,
      $configUpdater,
      $paragraphTypeUpdater,
      $clearSiteData,
    );

    $page = [];
    $sut->pageAttachments($page);

    $this->assertSame(
      $expectedLibraries,
      $page['#attached']['library'] ?? []
    );
  }

  /**
   * Data provider for testPageAttachments().
   */
  public static function pageAttachmentsProvider(): array {
    return [
      'raven installed' => [TRUE, ['helfi_platform_config/sentry_ignore']],
      'raven missing' => [FALSE, []],
    ];
  }

}
