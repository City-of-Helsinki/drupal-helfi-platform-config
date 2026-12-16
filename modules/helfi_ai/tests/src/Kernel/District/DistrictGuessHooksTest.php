<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Kernel\District;

use ColinODell\PsrTestLogger\TestLogger;
use Drupal\Core\Database\Connection;
use Drupal\Core\Datetime\Entity\DateFormat;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\helfi_ai\District\DistrictGuessRepository;
use Drupal\helfi_ai\District\DistrictGuessScheduler;
use Drupal\helfi_ai\District\GuessState;
use Drupal\helfi_ai\Hook\DistrictGuessHooks;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Tests that saving and deleting nodes keeps the district guess table in sync.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuessHooks::class)]
#[UsesClass(DistrictGuessRepository::class)]
#[UsesClass(DistrictGuessScheduler::class)]
#[RunTestsInSeparateProcesses]
class DistrictGuessHooksTest extends EntityKernelTestBase {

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
    'helfi_ai_district_test',
  ];

  /**
   * The database connection.
   */
  private Connection $database;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('helfi_ai', [DistrictGuessRepository::TABLE]);
    $this->installConfig(['helfi_ai']);

    ConfigurableLanguage::createFromLangcode('fi')->save();
    ConfigurableLanguage::createFromLangcode('sv')->save();

    NodeType::create([
      'name' => 'Test',
      'type' => 'test_node_bundle',
    ])->save();

    // The audit log renders timestamps when comparing revisions.
    DateFormat::create([
      'id' => 'fallback',
      'pattern' => 'D, m/d/Y - H:i',
      'label' => 'Fallback',
    ])->save();

    $this->database = $this->container->get('database');
  }

  /**
   * Creates a published node with Finnish and Swedish translations.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved node.
   */
  private function createTranslatedNode(): NodeInterface {
    $node = Node::create([
      'type' => 'test_node_bundle',
      'title' => 'Kallion kirjasto',
      'langcode' => 'fi',
      'status' => 1,
    ]);
    $node->addTranslation('sv', ['title' => 'Berghälls bibliotek', 'status' => 1]);
    $node->save();
    return $node;
  }

  /**
   * Gets the guess table rows of a node, keyed by language.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   *
   * @return array<string, array{state: string, changed: int}>
   *   The state and change time of each row.
   */
  private function getRows(NodeInterface $node): array {
    $rows = [];
    $result = $this->database->select(DistrictGuessRepository::TABLE, 'g')
      ->fields('g', ['langcode', 'state', 'changed'])
      ->condition('entity_type', 'node')
      ->condition('entity_id', (string) $node->id())
      ->orderBy('langcode')
      ->execute();
    $this->assertNotNull($result);
    foreach ($result as $row) {
      $rows[(string) $row->langcode] = [
        'state' => (string) $row->state,
        'changed' => (int) $row->changed,
      ];
    }
    return $rows;
  }

  /**
   * Sets all rows of a node ready, with a recognizable change time.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   */
  private function setRowsReady(NodeInterface $node): void {
    $this->database->update(DistrictGuessRepository::TABLE)
      ->fields(['state' => GuessState::Ready->value, 'changed' => 1])
      ->condition('entity_type', 'node')
      ->condition('entity_id', (string) $node->id())
      ->execute();
  }

  /**
   * Nothing is written when no module subscribes to the input event.
   */
  public function testNoSubscribers(): void {
    $this->disableModules(['helfi_ai_district_test']);
    $this->database = $this->container->get('database');

    $node = $this->createTranslatedNode();

    $this->assertSame([], $this->getRows($node));
    $count = $this->database->select(DistrictGuessRepository::TABLE, 'g')
      ->countQuery()
      ->execute()
      ?->fetchField();
    $this->assertEquals(0, $count);
  }

  /**
   * Inserting a node marks each translation pending.
   */
  public function testInsertMarksAllTranslations(): void {
    $node = $this->createTranslatedNode();

    $rows = $this->getRows($node);
    $this->assertSame(['fi', 'sv'], array_keys($rows));
    $this->assertSame(GuessState::Pending->value, $rows['fi']['state']);
    $this->assertSame(GuessState::Pending->value, $rows['sv']['state']);
  }

  /**
   * Saving an unchanged node leaves existing rows alone.
   */
  public function testUnchangedSaveKeepsRows(): void {
    $node = $this->createTranslatedNode();
    $this->setRowsReady($node);

    $node = $this->reloadNode($node);
    $node->save();

    $expected = [
      'fi' => ['state' => GuessState::Ready->value, 'changed' => 1],
      'sv' => ['state' => GuessState::Ready->value, 'changed' => 1],
    ];
    $this->assertSame($expected, $this->getRows($node));
  }

  /**
   * Changing one translation marks only that translation.
   */
  public function testChangedTranslationIsMarked(): void {
    $node = $this->createTranslatedNode();
    $this->setRowsReady($node);

    $node = $this->reloadNode($node);
    $node->getTranslation('sv')->setTitle('Kallio bibliotek');
    $node->save();

    $rows = $this->getRows($node);
    $this->assertSame(['state' => GuessState::Ready->value, 'changed' => 1], $rows['fi']);
    $this->assertSame(GuessState::Pending->value, $rows['sv']['state']);
    $this->assertGreaterThan(1, $rows['sv']['changed']);
  }

  /**
   * An unchanged translation without a row gets one.
   */
  public function testUnchangedTranslationWithoutRowIsMarked(): void {
    $node = $this->createTranslatedNode();
    $this->setRowsReady($node);
    $this->database->delete(DistrictGuessRepository::TABLE)
      ->condition('entity_id', (string) $node->id())
      ->condition('langcode', 'sv')
      ->execute();

    $node = $this->reloadNode($node);
    $node->save();

    $rows = $this->getRows($node);
    $this->assertSame(['state' => GuessState::Ready->value, 'changed' => 1], $rows['fi']);
    $this->assertSame(GuessState::Pending->value, $rows['sv']['state']);
  }

  /**
   * Saving a draft revision does not touch the rows.
   */
  public function testNonDefaultRevisionIsSkipped(): void {
    $node = $this->createTranslatedNode();
    $this->setRowsReady($node);

    $node = $this->reloadNode($node);
    $node->setNewRevision();
    $node->isDefaultRevision(FALSE);
    $node->setTitle('Töölön kirjasto');
    $node->getTranslation('sv')->setTitle('Tölö bibliotek');
    $node->save();

    $expected = [
      'fi' => ['state' => GuessState::Ready->value, 'changed' => 1],
      'sv' => ['state' => GuessState::Ready->value, 'changed' => 1],
    ];
    $this->assertSame($expected, $this->getRows($node));
  }

  /**
   * Deleting a node deletes the rows of all its translations.
   */
  public function testNodeDeleteRemovesRows(): void {
    $node = $this->createTranslatedNode();
    $other = $this->createTranslatedNode();

    $node->delete();

    $this->assertSame([], $this->getRows($node));
    $this->assertCount(2, $this->getRows($other));
  }

  /**
   * Deleting a translation deletes only its row.
   */
  public function testTranslationDeleteRemovesRow(): void {
    $node = $this->createTranslatedNode();
    $this->setRowsReady($node);

    $node = $this->reloadNode($node);
    $node->removeTranslation('sv');
    $node->save();

    $this->assertSame(['fi' => ['state' => GuessState::Ready->value, 'changed' => 1]], $this->getRows($node));
  }

  /**
   * The rows are written only after the surrounding transaction commits.
   */
  public function testWriteAfterCommit(): void {
    $transaction = $this->database->startTransaction();
    $node = $this->createTranslatedNode();

    $this->assertSame([], $this->getRows($node));
    $transaction->commitOrRelease();
    unset($transaction);

    $this->assertSame(['fi', 'sv'], array_keys($this->getRows($node)));
  }

  /**
   * Nothing is written when the surrounding transaction is rolled back.
   */
  public function testNothingWrittenOnRollback(): void {
    $transaction = $this->database->startTransaction();
    $node = $this->createTranslatedNode();
    $id = (string) $node->id();
    $transaction->rollBack();
    unset($transaction);

    $count = $this->database->select(DistrictGuessRepository::TABLE, 'g')
      ->condition('entity_id', $id)
      ->countQuery()
      ->execute()
      ?->fetchField();
    $this->assertEquals(0, $count);
    $this->assertNull(Node::load($id));
  }

  /**
   * A failing write is logged and does not break saving or deleting.
   */
  public function testRepositoryFailureIsLogged(): void {
    $logger = new TestLogger();
    $this->container->get('logger.factory')->addLogger($logger);
    $this->database->schema()->dropTable(DistrictGuessRepository::TABLE);

    $node = $this->createTranslatedNode();

    $this->assertNotNull($node->id());
    $this->assertInstanceOf(NodeInterface::class, Node::load($node->id()));
    $this->assertGuessTableErrorLogged($logger);

    $logger->reset();
    $node->delete();
    $this->assertNull(Node::load($node->id()));
    $this->assertGuessTableErrorLogged($logger);
  }

  /**
   * Asserts that the guess table error was logged on the helfi_ai channel.
   *
   * @param \ColinODell\PsrTestLogger\TestLogger $logger
   *   The logger.
   */
  private function assertGuessTableErrorLogged(TestLogger $logger): void {
    $errors = array_filter($logger->records, fn (array $record): bool => $record['level'] === RfcLogLevel::ERROR
      && ($record['context']['channel'] ?? NULL) === 'helfi_ai'
      && str_starts_with((string) $record['message'], 'Could not update the district guess table')
      && !empty($record['context']['@message']));
    $this->assertCount(1, $errors);
  }

  /**
   * Loads a node fresh from storage.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   *
   * @return \Drupal\node\NodeInterface
   *   The reloaded node.
   */
  private function reloadNode(NodeInterface $node): NodeInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $storage->resetCache([$node->id()]);
    $loaded = $storage->load($node->id());
    $this->assertInstanceOf(NodeInterface::class, $loaded);
    return $loaded;
  }

}
