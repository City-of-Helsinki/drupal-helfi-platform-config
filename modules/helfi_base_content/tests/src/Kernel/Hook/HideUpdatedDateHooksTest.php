<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_base_content\Kernel\Hook;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\helfi_base_content\Hook\HideUpdatedDateHooks;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\Entity\ContentLanguageSettings;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\Test;

/**
 * Tests the 'field_hide_updated_date' field and its hooks.
 */
#[Group('helfi_base_content')]
#[RunTestsInSeparateProcesses]
class HideUpdatedDateHooksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_translation',
    'field',
    'helfi_base_content',
    'language',
    'node',
    'system',
    'text',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['language']);

    foreach (['fi', 'sv'] as $langcode) {
      ConfigurableLanguage::createFromLangcode($langcode)->save();
    }

    $this->installShippedFieldStorage();
  }

  /**
   * Installs the field storage shipped with helfi_base_content.
   */
  private function installShippedFieldStorage(): void {
    $data = $this->readShippedConfig('helfi_base_content', 'field.storage.node.' . HideUpdatedDateHooks::FIELD_NAME);
    FieldStorageConfig::create($data)->save();
  }

  /**
   * Creates a translatable node type with the shipped field config.
   *
   * @param string $module
   *   The module shipping the field config.
   * @param string $bundle
   *   The node bundle.
   */
  private function installBundle(string $module, string $bundle): void {
    NodeType::create(['type' => $bundle, 'name' => $bundle])->save();

    ContentLanguageSettings::loadByEntityTypeBundle('node', $bundle)
      ->setDefaultLangcode('fi')
      ->setThirdPartySetting('content_translation', 'enabled', TRUE)
      ->save();

    $data = $this->readShippedConfig($module, sprintf('field.field.node.%s.%s', $bundle, HideUpdatedDateHooks::FIELD_NAME));
    FieldConfig::create($data)->save();
  }

  /**
   * Reads a config file from the module's config/install directory.
   *
   * @param string $module
   *   The module name.
   * @param string $name
   *   The config name.
   *
   * @return array<string, mixed>
   *   The config data.
   */
  private function readShippedConfig(string $module, string $name): array {
    $path = $this->container->get('extension.list.module')->getPath($module);
    $data = (new FileStorage($path . '/config/install'))->read($name);
    $this->assertIsArray($data, sprintf('Config %s is shipped with %s.', $name, $module));
    unset($data['uuid'], $data['dependencies']);
    return $data;
  }

  /**
   * Creates a node with fi, sv and en translations.
   *
   * @param string $bundle
   *   The node bundle.
   *
   * @return \Drupal\node\NodeInterface
   *   The node.
   */
  private function createTranslatedNode(string $bundle): NodeInterface {
    $node = Node::create([
      'type' => $bundle,
      'title' => 'Test fi',
      'langcode' => 'fi',
    ]);
    $node->addTranslation('sv', ['title' => 'Test sv']);
    $node->addTranslation('en', ['title' => 'Test en']);
    $node->save();
    return $node;
  }

  /**
   * Data provider for the content types using the field.
   *
   * @return array<string, array{string, string}>
   *   The module and bundle.
   */
  public static function bundleProvider(): array {
    return [
      'page' => ['helfi_node_page', 'page'],
      'landing_page' => ['helfi_node_landing_page', 'landing_page'],
    ];
  }

  /**
   * Tests that the updated date is shown by default.
   */
  #[Test]
  #[DataProvider('bundleProvider')]
  public function testUpdatedDateIsShownByDefault(string $module, string $bundle): void {
    $this->installBundle($module, $bundle);
    $node = $this->createTranslatedNode($bundle);

    $node = Node::load($node->id());
    $this->assertFalse((bool) $node->get(HideUpdatedDateHooks::FIELD_NAME)->value);
  }

  /**
   * Tests that hiding the updated date is saved for all languages.
   */
  #[Test]
  #[DataProvider('bundleProvider')]
  public function testHidingUpdatedDateAppliesToAllLanguages(string $module, string $bundle): void {
    $this->installBundle($module, $bundle);
    $node = $this->createTranslatedNode($bundle);

    $definition = $node->getFieldDefinition(HideUpdatedDateHooks::FIELD_NAME);
    $this->assertFalse($definition->isTranslatable());

    // Hide the updated date via the Swedish translation.
    $translation = $node->getTranslation('sv');
    $translation->set(HideUpdatedDateHooks::FIELD_NAME, TRUE);
    $translation->save();

    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $node = Node::load($node->id());

    foreach (['fi', 'sv', 'en'] as $langcode) {
      $this->assertTrue(
        (bool) $node->getTranslation($langcode)->get(HideUpdatedDateHooks::FIELD_NAME)->value,
        sprintf('Updated date is hidden for the %s translation.', $langcode),
      );
    }

    // Showing the updated date again also applies to all translations.
    $node->getTranslation('en')->set(HideUpdatedDateHooks::FIELD_NAME, FALSE)->save();
    $this->container->get('entity_type.manager')->getStorage('node')->resetCache();
    $node = Node::load($node->id());

    foreach (['fi', 'sv', 'en'] as $langcode) {
      $this->assertFalse((bool) $node->getTranslation($langcode)->get(HideUpdatedDateHooks::FIELD_NAME)->value);
    }
  }

  /**
   * Tests that the field is moved to the meta information group.
   */
  #[Test]
  public function testFieldIsMovedToMetaInformation(): void {
    $hooks = new HideUpdatedDateHooks();
    $formState = new FormState();

    // Forms without the field are left untouched.
    $form = ['title' => ['#weight' => 0]];
    $hooks->nodeFormAlter($form, $formState);
    $this->assertSame(['title' => ['#weight' => 0]], $form);

    $form = [
      HideUpdatedDateHooks::FIELD_NAME => ['#weight' => 10],
      'field_metatags' => ['#weight' => 5],
    ];
    $hooks->nodeFormAlter($form, $formState);
    $this->assertSame('admin_metainformation', $form[HideUpdatedDateHooks::FIELD_NAME]['#group']);
    $this->assertContains([HideUpdatedDateHooks::class, 'afterBuild'], $form['#after_build']);

    // The field is placed right above the metatags field.
    $form = HideUpdatedDateHooks::afterBuild($form, $formState);
    $this->assertSame(4.5, $form[HideUpdatedDateHooks::FIELD_NAME]['#weight']);
    $this->assertLessThan($form['field_metatags']['#weight'], $form[HideUpdatedDateHooks::FIELD_NAME]['#weight']);

    // Without the metatags field, the weight is left untouched.
    $form = [HideUpdatedDateHooks::FIELD_NAME => ['#weight' => 10]];
    $form = HideUpdatedDateHooks::afterBuild($form, $formState);
    $this->assertSame(10, $form[HideUpdatedDateHooks::FIELD_NAME]['#weight']);
  }

}
