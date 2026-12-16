<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Kernel\District;

use Drupal\helfi_ai\District\DistrictGuessRepository;
use Drupal\helfi_ai\Field\DistrictFieldDefinition;
use Drupal\helfi_ai\Field\DistrictItemList;
use Drupal\helfi_ai\Hook\DistrictGuessHooks;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\Normalizer\Value\CacheableNormalization;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Tests the computed 'district' base field.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictFieldDefinition::class)]
#[CoversClass(DistrictItemList::class)]
#[CoversClass(DistrictGuessHooks::class)]
#[UsesClass(DistrictGuessRepository::class)]
#[RunTestsInSeparateProcesses]
class DistrictFieldTest extends EntityKernelTestBase {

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
    'file',
    'serialization',
    'jsonapi',
    'helfi_ai',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('helfi_ai', [DistrictGuessRepository::TABLE]);
    $this->installConfig(['node', 'language']);

    ConfigurableLanguage::createFromLangcode('fi')->save();
    ConfigurableLanguage::createFromLangcode('sv')->save();

    NodeType::create([
      'name' => 'Test',
      'type' => 'test_node_bundle',
    ])->save();
  }

  /**
   * Creates a node with a Swedish translation.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved node.
   */
  private function createTranslatedNode(): NodeInterface {
    $node = Node::create([
      'type' => 'test_node_bundle',
      'title' => 'Laajasalo',
      'langcode' => 'fi',
    ]);
    $node->addTranslation('sv', ['title' => 'Degerö']);
    $node->save();

    return $node;
  }

  /**
   * Loads a node without the entity cache.
   *
   * @param int|string $id
   *   The node ID.
   *
   * @return \Drupal\node\NodeInterface
   *   The node.
   */
  private function reloadNode(int|string $id): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$id]);
    $node = $storage->load($id);
    $this->assertInstanceOf(NodeInterface::class, $node);
    return $node;
  }

  /**
   * The field is a computed, single-valued node base field without storage.
   */
  public function testFieldDefinition(): void {
    $fieldManager = $this->container->get('entity_field.manager');

    $definition = $fieldManager->getBaseFieldDefinitions('node')['district'] ?? NULL;
    $this->assertNotNull($definition);
    $this->assertSame('integer', $definition->getType());
    $this->assertSame(DistrictItemList::class, $definition->getClass());
    $this->assertTrue($definition->isComputed());
    $this->assertTrue($definition->isReadOnly());
    $this->assertTrue($definition->isTranslatable());
    $this->assertSame(1, $definition->getFieldStorageDefinition()->getCardinality());
    $this->assertFalse($definition->isDisplayConfigurable('form'));
    $this->assertFalse($definition->isDisplayConfigurable('view'));

    // Other entity types do not get the field.
    $this->assertArrayNotHasKey('district', $fieldManager->getBaseFieldDefinitions('user'));
    $this->assertArrayNotHasKey('district', $fieldManager->getBaseFieldDefinitions('entity_test'));

    // The field has no storage of its own.
    $this->assertTrue($definition->getFieldStorageDefinition()->hasCustomStorage());
    $this->assertArrayNotHasKey('district', $fieldManager->getFieldStorageDefinitions('node'));
    $schema = $this->container->get('database')->schema();
    $this->assertFalse($schema->tableExists('node__district'));
    $this->assertFalse($schema->tableExists('node_revision__district'));
    foreach (['node', 'node_field_data', 'node_field_revision', 'node_revision'] as $table) {
      $this->assertTrue($schema->tableExists($table));
      $this->assertFalse($schema->fieldExists($table, 'district'), $table);
    }
    // The installed node schema matches the definitions, the field included.
    $this->assertArrayNotHasKey('node', $this->container->get('entity.definition_update_manager')->getChangeSummary());
  }

  /**
   * Each translation reads its own row of the guess table.
   */
  public function testValuePerTranslation(): void {
    $node = Node::create(['type' => 'test_node_bundle', 'title' => 'New', 'langcode' => 'fi']);
    $this->assertTrue($node->get('district')->isEmpty());
    $this->assertNull($node->get('district')->value);

    $node = $this->createTranslatedNode();
    $id = (string) $node->id();
    $this->assertTrue($this->reloadNode($id)->get('district')->isEmpty());

    $this->container->get('database')->insert(DistrictGuessRepository::TABLE)
      ->fields([
        'entity_type' => 'node',
        'entity_id' => $id,
        'langcode' => 'fi',
        'state' => 'ready',
        'district' => 49,
      ])
      ->execute();
    // A pending row of the Swedish translation without a guess.
    $this->container->get('database')->insert(DistrictGuessRepository::TABLE)
      ->fields([
        'entity_type' => 'node',
        'entity_id' => $id,
        'langcode' => 'sv',
        'state' => 'pending',
      ])
      ->execute();
    // Another node with the same ID in another entity type does not leak in.
    $this->container->get('database')->insert(DistrictGuessRepository::TABLE)
      ->fields([
        'entity_type' => 'tpr_service',
        'entity_id' => $id,
        'langcode' => 'sv',
        'state' => 'ready',
        'district' => 1,
      ])
      ->execute();

    $node = $this->reloadNode($id);
    $this->assertSame('fi', $node->language()->getId());
    $this->assertSame(49, $node->get('district')->value);
    $this->assertCount(1, $node->get('district'));
    $this->assertNull($node->getTranslation('sv')->get('district')->value);
    $this->assertTrue($node->getTranslation('sv')->get('district')->isEmpty());

    // Reading the field does not make the node look edited.
    $this->assertFalse($node->hasTranslationChanges());
    $this->assertFalse($node->getTranslation('sv')->hasTranslationChanges());
  }

  /**
   * The field is not exposed, not even to administrators.
   */
  public function testFieldAccess(): void {
    $role = Role::create(['id' => 'administrator', 'label' => 'Administrator', 'is_admin' => TRUE]);
    $role->save();
    $admin = $this->createUser();
    $admin->addRole('administrator');
    $admin->save();

    $node = $this->createTranslatedNode();

    // The administrator has access to other fields.
    $this->assertTrue($node->get('title')->access('view', $admin));
    $this->assertTrue($node->get('title')->access('edit', $admin));

    $this->assertFalse($node->get('district')->access('view', $admin));
    $this->assertFalse($node->get('district')->access('edit', $admin));
    $this->assertFalse($node->getTranslation('sv')->get('district')->access('view', $admin));
  }

  /**
   * Serialized output does not contain the district, even with a guess.
   */
  public function testNotSerialized(): void {
    Role::create(['id' => 'administrator', 'label' => 'Administrator', 'is_admin' => TRUE])->save();
    $admin = $this->createUser();
    $admin->addRole('administrator');
    $admin->save();
    $this->setCurrentUser($admin);

    $node = $this->createTranslatedNode();
    $id = (string) $node->id();
    $this->container->get('database')->merge(DistrictGuessRepository::TABLE)
      ->keys(['entity_type' => 'node', 'entity_id' => $id, 'langcode' => 'fi'])
      ->fields(['state' => 'ready', 'district' => 49])
      ->execute();
    $node = $this->reloadNode($id);
    $this->assertSame(49, $node->get('district')->value);

    // The serialization module skips the field.
    $normalized = $this->container->get('serializer')->normalize($node, 'json', ['account' => $admin]);
    $this->assertIsArray($normalized);
    $this->assertArrayHasKey('title', $normalized);
    $this->assertArrayNotHasKey('district', $normalized);
    $this->assertStringNotContainsString('district', (string) $this->container->get('serializer')->serialize($node, 'json', ['account' => $admin]));

    // JSON:API knows the field and has its value, but omits it.
    $resourceType = $this->container->get('jsonapi.resource_type.repository')->get('node', 'test_node_bundle');
    $this->assertNotNull($resourceType);
    $this->assertTrue($resourceType->hasField('district'));
    $resourceObject = ResourceObject::createFromEntity($resourceType, $node);
    $this->assertTrue($resourceObject->hasField('district'));
    $this->assertSame(49, $resourceObject->getField('district')?->value);

    $normalization = $this->container->get('jsonapi.serializer')->normalize($resourceObject, 'api_json', [
      'resource_type' => $resourceType,
      'account' => $admin,
    ]);
    $this->assertInstanceOf(CacheableNormalization::class, $normalization);
    $data = $normalization->getNormalization();
    $this->assertIsArray($data);
    $this->assertSame('Laajasalo', $data['attributes']['title'] ?? NULL);
    $this->assertArrayNotHasKey('district', $data['attributes'] ?? []);
    $this->assertArrayNotHasKey('district', $data['relationships'] ?? []);
  }

}
