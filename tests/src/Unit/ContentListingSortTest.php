<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_platform_config\Unit;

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
   * @return array<string, array{string, string}>
   *   The view config path and the update time column.
   */
  public static function viewProvider(): array {
    $views = [
      'content' => ['hdbt_admin_tools/config/rewrite/views.view.content.yml', 'changed_at'],
      'dashboard_your_content' => ['helfi_users/config/install/views.view.dashboard_your_content.yml', 'changed_at'],
    ];

    foreach (['tpr_unit', 'tpr_service', 'tpr_errand_service', 'tpr_service_channel'] as $type) {
      $views[$type] = ["helfi_tpr_config/config/rewrite/views.view.{$type}_list.yml", 'content_translation_changed'];
    }
    return $views;
  }

  /**
   * Tests the default sort of the view's table style.
   *
   * @param string $path
   *   The view config path, relative to the modules directory.
   * @param string $column
   *   The update time column.
   */
  #[DataProvider('viewProvider')]
  public function testDefaultSort(string $path, string $column): void {
    $view = Yaml::parseFile(dirname(__DIR__, 3) . '/modules/' . $path);
    $style = $view['display']['default']['display_options']['style']['options'];

    $this->assertSame($column, $style['default']);
    $this->assertSame('desc', $style['info'][$column]['default_sort_order']);
  }

}
