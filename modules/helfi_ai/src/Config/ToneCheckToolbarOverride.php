<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Config;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryOverrideInterface;
use Drupal\Core\Config\StorableConfigBase;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\helfi_api_base\Environment\ActiveProjectRoles;
use Drupal\helfi_api_base\Environment\EnvironmentEnum;
use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_api_base\Environment\ProjectRoleEnum;

/**
 * Add the AI tone check button to editor toolbars.
 */
final class ToneCheckToolbarOverride implements ConfigFactoryOverrideInterface {

  /**
   * Editor formats.
   */
  private const array EDITORS = [
    'editor.editor.full_html',
    'editor.editor.minimal',
  ];

  /**
   * Environments where AI tone check is enabled.
   *
   * @todo UHF-13927 Remove when AI tone check is enabled in production.
   */
  private const array ENABLED_ENVIRONMENTS = [
    EnvironmentEnum::Local,
    EnvironmentEnum::Test,
  ];

  /**
   * A state for the tone check feature.
   */
  private ?bool $toneCheckEnabled = NULL;

  public function __construct(
    private readonly StorageInterface $configStorage,
    private readonly AccountProxyInterface $currentUser,
    private readonly ActiveProjectRoles $projectRoles,
    private readonly EnvironmentResolverInterface $environmentResolver,
  ) {
  }

  /**
   * {@inheritdoc}
   *
   * @param string[] $names
   *   The config names.
   *
   * @return array<string, mixed>
   *   The config overrides.
   */
  public function loadOverrides($names) : array {
    $overrides = [];
    $targets = array_intersect($names, self::EDITORS);

    if (!$targets || !$this->toneCheckEnabled()) {
      return $overrides;
    }

    foreach ($targets as $name) {
      $items = $this->configStorage->read($name)['settings']['toolbar']['items'] ?? NULL;

      // Skip editors without a toolbar or with the button already present.
      if (!is_array($items) || in_array('aiToneCheck', $items, TRUE)) {
        continue;
      }
      $overrides[$name]['settings']['toolbar']['items'] = $this->addToneCheck($items);
    }
    return $overrides;
  }

  /**
   * Check whether the tone check feature is enabled.
   *
   * @return bool
   *   TRUE if enabled.
   */
  private function toneCheckEnabled() : bool {
    if ($this->toneCheckEnabled === NULL) {
      $this->toneCheckEnabled = $this->currentUser->hasPermission('use helfi ai tone check')
        && $this->isEnabled();
    }
    return $this->toneCheckEnabled;
  }

  /**
   * Checks if AI tone check is enabled for the active site and environment.
   *
   * @return bool
   *   TRUE if AI tone check is enabled.
   *
   * @todo UHF-13927 Remove the environment check when AI tone check is enabled in production.
   *
   * @see \Drupal\helfi_ai\ToneCheck\ToneCheckPrecheck::isEnabled()
   */
  private function isEnabled(): bool {
    if (
      !$this->projectRoles->hasRole(ProjectRoleEnum::Core) &&
      $this->environmentResolver->getActiveProject()->getName() !== Project::PAATOKSET
    ) {
      return FALSE;
    }

    try {
      $environment = EnvironmentEnum::tryFrom($this->environmentResolver->getActiveEnvironmentName());

      return in_array($environment, self::ENABLED_ENVIRONMENTS, TRUE);
    }
    catch (\InvalidArgumentException) {
      return FALSE;
    }
  }

  /**
   * Insert the tone check button to the CKEditor toolbar.
   *
   * @param string[] $items
   *   The current toolbar items.
   *
   * @return string[]
   *   The toolbar items with the button added.
   */
  private function addToneCheck(array $items) : array {
    $position = array_search('sourceEditing', $items, TRUE);

    if ($position === FALSE) {
      return [...$items, '|', 'aiToneCheck'];
    }
    // Place the button and separator before source editing.
    array_splice($items, (int) $position, 0, ['aiToneCheck', '|']);
    return $items;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheSuffix() : string {
    return 'helfi_ai_tone_check';
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata($name) : CacheableMetadata {
    return new CacheableMetadata();
  }

  /**
   * {@inheritdoc}
   */
  public function createConfigObject($name, $collection = StorageInterface::DEFAULT_COLLECTION) : ?StorableConfigBase {
    return NULL;
  }

}
