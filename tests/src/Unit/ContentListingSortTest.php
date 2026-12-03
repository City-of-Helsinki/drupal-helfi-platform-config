<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_platform_config\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\helfi_platform_config\ConfigUpdate\ConfigUpdaterInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests that content listings sort by the update time by default.
 */
#[Group('helfi_platform_config')]
final class ContentListingSortTest extends UnitTestCase {

  /**
   * Data provider for the content listing views.
   *
   * @return array<string, array{string, string, array<string, string>}>
   *   The view config path, the update time column and its labels by langcode.
   */
  public static function viewProvider(): array {
    $labels = ['en' => 'Updated', 'fi' => 'Päivitetty', 'sv' => 'Uppdaterad'];
    $views = [
      'content' => [
        'modules/hdbt_admin_tools/config/rewrite/views.view.content.yml',
        'changed_at',
        $labels,
      ],
      'dashboard_your_content' => [
        'modules/helfi_users/config/install/views.view.dashboard_your_content.yml',
        'changed_at',
        $labels,
      ],
    ];

    // The English TPR labels come from the helfi_tpr module.
    unset($labels['en']);

    foreach (['tpr_unit', 'tpr_service', 'tpr_errand_service', 'tpr_service_channel'] as $type) {
      $views["{$type}_list"] = [
        "modules/helfi_tpr_config/config/rewrite/views.view.{$type}_list.yml",
        'content_translation_changed',
        $labels,
      ];
    }
    return $views;
  }

  /**
   * Tests that every table display sorts by the update time, newest first.
   *
   * @param string $path
   *   The view config path, relative to the module root.
   * @param string $column
   *   The update time column.
   * @param array<string, string> $labels
   *   The expected column labels, keyed by langcode.
   */
  #[DataProvider('viewProvider')]
  public function testDefaultSort(string $path, string $column, array $labels): void {
    $view = $this->parse($path);
    $tables = 0;

    foreach ($view['display'] as $displayId => $display) {
      $style = $display['display_options']['style'] ?? NULL;

      // Displays without their own style inherit the default display's.
      if ($style === NULL) {
        continue;
      }
      $tables++;
      $this->assertSame('table', $style['type'], $displayId);
      $this->assertSame($column, $style['options']['default'], $displayId);
      $this->assertSame('desc', $style['options']['info'][$column]['default_sort_order'], $displayId);
    }
    $this->assertGreaterThan(0, $tables);

    foreach ($labels as $langcode => $label) {
      $config = $langcode === 'en' ? $view : $this->parse(preg_replace(
        '#/config/(install|rewrite)/#',
        "/config/install/language/$langcode/",
        $path,
      ));
      $this->assertSame($label, $config['display']['default']['display_options']['fields'][$column]['label'], $langcode);
    }
  }

  /**
   * Tests that the update hooks re-import the module configuration.
   */
  public function testUpdateHooks(): void {
    $modules = [
      'hdbt_admin_tools' => 'hdbt_admin_tools_update_11001',
      'helfi_users' => 'helfi_users_update_11002',
      'helfi_tpr_config' => 'helfi_tpr_config_update_11003',
    ];
    $updated = [];
    $configUpdater = $this->createMock(ConfigUpdaterInterface::class);
    $configUpdater->expects($this->exactly(count($modules)))
      ->method('update')
      ->willReturnCallback(function (string ...$names) use (&$updated): void {
        array_push($updated, ...$names);
      });

    $container = new ContainerBuilder();
    $container->set('helfi_platform_config.config_update_helper', $configUpdater);
    \Drupal::setContainer($container);

    foreach ($modules as $module => $function) {
      require_once $this->root() . "/modules/$module/$module.install";
      $function();
    }
    $this->assertSame(array_keys($modules), $updated);
  }

  /**
   * Gets the module root.
   *
   * @return string
   *   The module root.
   */
  private function root(): string {
    return dirname(__DIR__, 3);
  }

  /**
   * Parses the given config file.
   *
   * @param string $path
   *   The config path, relative to the module root.
   *
   * @return array<string, mixed>
   *   The config.
   */
  private function parse(string $path): array {
    $config = Yaml::parseFile($this->root() . '/' . $path);
    $this->assertIsArray($config);
    return $config;
  }

}
