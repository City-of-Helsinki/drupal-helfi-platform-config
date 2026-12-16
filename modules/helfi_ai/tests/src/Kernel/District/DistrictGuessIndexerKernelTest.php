<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Kernel\District;

use Drupal\helfi_ai\District\DistrictGuessIndexer;
use Drupal\helfi_ai\District\DistrictGuessRepository;
use Drupal\helfi_api_base\Environment\EnvironmentEnum;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\Tests\helfi_api_base\Traits\EnvironmentResolverTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that a changed guess reaches the entity cache and search indexes.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuessIndexer::class)]
#[RunTestsInSeparateProcesses]
class DistrictGuessIndexerKernelTest extends EntityKernelTestBase {

  use EnvironmentResolverTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'helfi_platform_config',
    'diff',
    'helfi_api_base',
    'config_rewrite',
    'node',
    'language',
    'helfi_ai',
    'system',
    'search_api',
    'search_api_test',
  ];

  /**
   * A page with a Finnish translation.
   */
  private NodeInterface $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->setActiveProject(Project::ASUMINEN, EnvironmentEnum::Test);
    $this->installEntitySchema('node');
    $this->installEntitySchema('search_api_task');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('search_api', ['search_api_item']);
    $this->installSchema('helfi_platform_config', ['helfi_entity_task']);
    $this->installSchema('helfi_ai', [DistrictGuessRepository::TABLE]);
    $this->installConfig(['system', 'language', 'search_api', 'helfi_ai']);

    ConfigurableLanguage::createFromLangcode('fi')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    Server::create([
      'id' => 'test_server',
      'name' => 'Test server',
      'backend' => 'search_api_test',
    ])->save();
    $this->createIndex('with_district', TRUE);
    $this->createIndex('without_district', FALSE);

    $this->node = Node::create(['type' => 'page', 'title' => 'Page']);
    $this->node->addTranslation('fi', ['title' => 'Sivu']);
    $this->node->save();

    // Start from a state where every item has been indexed.
    $this->container->get('database')->update('search_api_item')
      ->fields(['status' => 0, 'changed' => 1])
      ->execute();
  }

  /**
   * Creates a node index.
   *
   * @param string $id
   *   The index ID.
   * @param bool $district
   *   Whether the index has the district field.
   */
  private function createIndex(string $id, bool $district): void {
    $fields = [
      'title' => [
        'label' => 'Title',
        'type' => 'string',
        'datasource_id' => 'entity:node',
        'property_path' => 'title',
      ],
    ];
    if ($district) {
      $fields['district'] = [
        'label' => 'District',
        'type' => 'integer',
        'datasource_id' => 'entity:node',
        'property_path' => 'district',
      ];
    }
    Index::create([
      'id' => $id,
      'name' => $id,
      'status' => TRUE,
      'server' => 'test_server',
      'datasource_settings' => ['entity:node' => []],
      'tracker_settings' => ['default' => []],
      'field_settings' => $fields,
      'options' => ['index_directly' => FALSE],
    ])->save();
  }

  /**
   * Gets the items that need indexing.
   *
   * @return array<string, list<string>>
   *   The item IDs, keyed by index ID.
   */
  private function changedItems(): array {
    $result = $this->container->get('database')->select('search_api_item', 'i')
      ->fields('i', ['index_id', 'item_id'])
      ->condition('status', 1)
      ->orderBy('item_id')
      ->execute();
    $this->assertNotNull($result);

    $items = ['with_district' => [], 'without_district' => []];
    foreach ($result->fetchAll() as $row) {
      $items[$row->index_id][] = $row->item_id;
    }
    return $items;
  }

  /**
   * Only the indexes with the district field reindex the translation.
   */
  public function testRefreshMarksIndexedTranslation(): void {
    $id = $this->node->id();
    // The indexes track both translations.
    $tracked = $this->container->get('database')->select('search_api_item', 'i')
      ->condition('index_id', 'with_district')
      ->countQuery()
      ->execute()?->fetchField();
    $this->assertSame(2, (int) $tracked);
    $this->assertSame(['with_district' => [], 'without_district' => []], $this->changedItems());

    $indexer = $this->container->get(DistrictGuessIndexer::class);
    $indexer->refresh($this->node->getTranslation('fi'));

    $this->assertSame([
      'with_district' => ["entity:node/$id:fi"],
      'without_district' => [],
    ], $this->changedItems());
  }

  /**
   * Refreshing resets the entity cache, so the new guess can be read.
   */
  public function testRefreshResetsEntityCache(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $id = (string) $this->node->id();
    $cached = $storage->load($id);
    $this->assertInstanceOf(NodeInterface::class, $cached);
    $this->assertSame($cached, $storage->load($id));

    $this->container->get(DistrictGuessIndexer::class)->refresh($this->node->getTranslation('fi'));

    $this->assertNotSame($cached, $storage->load($id));
  }

  /**
   * The indexer works without Search API.
   */
  public function testWithoutSearchApi(): void {
    $this->disableModules(['search_api_test', 'search_api']);
    $this->assertFalse($this->container->has('search_api.entity_datasource.tracking_manager'));

    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node = $storage->load($this->node->id());
    $this->assertInstanceOf(NodeInterface::class, $node);

    $indexer = $this->container->get(DistrictGuessIndexer::class);
    $this->assertInstanceOf(DistrictGuessIndexer::class, $indexer);
    $indexer->refresh($node->getTranslation('fi'));

    $this->assertNotSame($node, $storage->load($this->node->id()));
  }

}
