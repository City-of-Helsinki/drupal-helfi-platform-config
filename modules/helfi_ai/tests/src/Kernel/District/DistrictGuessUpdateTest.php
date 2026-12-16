<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Kernel\District;

use Drupal\helfi_ai\District\DistrictGuessRepository;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Tests the update hook that creates the district guess table.
 */
#[Group('helfi_ai')]
#[UsesClass(DistrictGuessRepository::class)]
#[RunTestsInSeparateProcesses]
class DistrictGuessUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'language',
    'helfi_platform_config',
    'diff',
    'helfi_api_base',
    'config_rewrite',
    'helfi_ai',
  ];

  /**
   * The update hook creates the table once and keeps its rows after that.
   */
  public function testUpdateCreatesTable(): void {
    $this->container->get('module_handler')->loadInclude('helfi_ai', 'install');
    $schema = $this->container->get('database')->schema();

    $this->installSchema('helfi_ai', [DistrictGuessRepository::TABLE]);
    $schema->dropTable(DistrictGuessRepository::TABLE);
    $this->assertFalse($schema->tableExists(DistrictGuessRepository::TABLE));

    helfi_ai_update_11008();
    $this->assertTrue($schema->tableExists(DistrictGuessRepository::TABLE));
    foreach (array_keys(DistrictGuessRepository::schema()['fields']) as $field) {
      $this->assertTrue($schema->fieldExists(DistrictGuessRepository::TABLE, (string) $field), (string) $field);
    }

    // The table works with the repository.
    $repository = $this->container->get(DistrictGuessRepository::class);
    $repository->markPending('node', '1', 'fi');

    // Running again changes nothing.
    helfi_ai_update_11008();
    $this->assertTrue($schema->tableExists(DistrictGuessRepository::TABLE));
    $this->assertNotNull($repository->load('node', '1', 'fi'));
  }

}
