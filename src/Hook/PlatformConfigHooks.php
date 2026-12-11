<?php

declare(strict_types=1);

namespace Drupal\helfi_platform_config\Hook;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Attribute\RemoveHook;
use Drupal\helfi_platform_config\ConfigUpdate\ConfigUpdaterInterface;
use Drupal\helfi_platform_config\ConfigUpdate\ParagraphTypeUpdater;
use Drupal\helfi_platform_config\ClearSiteData;
use Drupal\locale\Hook\LocaleHooks;
use Drupal\locale\LocaleConfigManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations for platform config module.
 *
 * Remove locale module's modules_installed hook because it triggers
 * translation updates whenever modules are installed, which we don't want
 * to happen automatically.
 */
#[RemoveHook('modules_installed', class: LocaleHooks::class, method: 'modulesInstalled')]
class PlatformConfigHooks {

  use AutowireTrait;

  public function __construct(
    private readonly ModuleHandlerInterface $moduleHandler,
    private readonly ConfigUpdaterInterface $configUpdater,
    private readonly ParagraphTypeUpdater $paragraphTypeUpdater,
    private readonly ClearSiteData $clearSiteData,
    #[Autowire(service: 'locale.config_manager')]
    private readonly ?LocaleConfigManager $localeConfigManager = NULL,
  ) {
  }

  /**
   * Implements hook_modules_installed().
   */
  #[Hook('modules_installed')]
  public function modulesInstalled(array $modules, bool $is_syncing): void {

    if ($is_syncing) {
      return;
    }

    if ($this->moduleHandler->moduleExists('locale')) {
      $this->localeConfigManager?->updateDefaultConfigLangcodes();
    }

    foreach ($modules as $module) {
      $permissions = $this->moduleHandler->invoke($module, 'platform_config_grant_permissions');
      $this->configUpdater->updatePermissions($permissions ?? []);
    }

    $this->paragraphTypeUpdater->updateParagraphTargetTypes();
  }

  /**
   * Implements hook_page_attachments().
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$page): void {
    if (!$this->moduleHandler->moduleExists('raven')) {
      return;
    }

    // Add sentry_ignore library.
    $page['#attached']['library'][] = 'helfi_platform_config/sentry_ignore';
  }

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    // Disable the Clear-Site-Data header if it has expired.
    $this->clearSiteData->disableIfExpired();
  }

}
