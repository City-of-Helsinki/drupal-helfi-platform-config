<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Kernel\District;

use ColinODell\PsrTestLogger\TestLogger;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueInterface;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\helfi_ai\District\DistrictGuesser;
use Drupal\helfi_ai\District\DistrictInput;
use Drupal\helfi_ai\District\DistrictStorage;
use Drupal\helfi_ai\District\WfsException;
use Drupal\helfi_ai\Drush\Commands\DistrictGuessCommand;
use Drupal\helfi_ai\Event\DistrictGuessInputEvent;
use Drupal\helfi_ai\Field\DistrictItemList;
use Drupal\helfi_ai\Hook\DistrictGuessHooks;
use Drupal\helfi_ai\Plugin\QueueWorker\DistrictGuessQueueWorker;
use Drupal\helfi_ai\TextServices\TextServicesException;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\search_api\Entity\Index;
use Drupal\search_api\Entity\Server;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests guessing node districts in the background.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuessHooks::class)]
#[CoversClass(DistrictInput::class)]
#[CoversClass(DistrictGuessQueueWorker::class)]
#[CoversClass(DistrictGuessCommand::class)]
#[CoversClass(DistrictGuessInputEvent::class)]
#[CoversClass(DistrictItemList::class)]
#[CoversClass(DistrictStorage::class)]
#[RunTestsInSeparateProcesses]
class DistrictGuessTest extends EntityKernelTestBase {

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
    'search_api',
    'search_api_test',
  ];

  /**
   * The guesser answers by text: a district, an error or a callback.
   *
   * @var array<string, int|\Throwable|\Closure(): ?int>
   */
  private array $answers = [];

  /**
   * The guessed texts as "langcode:text".
   *
   * @var list<string>
   */
  private array $guessed = [];

  /**
   * The input listener that guesses pages from their title.
   *
   * @var \Closure(\Drupal\helfi_ai\Event\DistrictGuessInputEvent): void
   */
  private \Closure $listener;

  /**
   * The worker's logger.
   */
  private TestLogger $logger;

  /**
   * The Finnish node with a Swedish translation.
   */
  private NodeInterface $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('node');
    $this->installEntitySchema('search_api_task');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('search_api', ['search_api_item']);
    $this->installConfig(['system', 'search_api', 'helfi_ai']);
    $this->container->get('module_handler')->loadInclude('helfi_ai', 'install');
    helfi_ai_update_11008();

    ConfigurableLanguage::createFromLangcode('fi')->save();
    ConfigurableLanguage::createFromLangcode('sv')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    Role::create(['id' => RoleInterface::ANONYMOUS_ID, 'label' => 'Anonymous'])
      ->grantPermission('access content')
      ->save();
    Server::create(['id' => 'server', 'name' => 'Server', 'backend' => 'search_api_test'])->save();
    Index::create([
      'id' => 'index',
      'name' => 'Index',
      'server' => 'server',
      'datasource_settings' => ['entity:node' => []],
      'tracker_settings' => ['default' => []],
      'options' => ['index_directly' => FALSE],
    ])->save();

    $this->listener = function (DistrictGuessInputEvent $event): void {
      if ($event->entity->bundle() === 'page') {
        $event->text = (string) $event->entity->label();
      }
    };
    $this->container->get('event_dispatcher')->addListener(DistrictGuessInputEvent::class, $this->listener);

    $guesser = $this->createMock(DistrictGuesser::class);
    $guesser->method('guess')->willReturnCallback(function (string $text, string $langcode): ?int {
      $this->guessed[] = "$langcode:$text";
      $answer = $this->answers[$text] ?? throw new \LogicException("Unexpected guess: $text");
      if ($answer instanceof \Throwable) {
        throw $answer;
      }
      return $answer instanceof \Closure ? $answer() : $answer;
    });
    $this->container->set(DistrictGuesser::class, $guesser);
    $this->logger = new TestLogger();
    $this->container->set('logger.channel.helfi_ai', $this->logger);

    $this->node = Node::create(['type' => 'page', 'title' => 'Kallio', 'langcode' => 'fi']);
    $this->node->addTranslation('sv', ['title' => 'Berghäll']);
    $this->node->save();
  }

  /**
   * Gets the district guess queue.
   */
  private function queue(): QueueInterface {
    return $this->container->get('queue')->get(DistrictGuessQueueWorker::ID);
  }

  /**
   * Claims and deletes all queued items.
   *
   * @return list<mixed>
   *   The item data, in queue order.
   */
  private function claimQueued(): array {
    $data = [];
    while (is_object($item = $this->queue()->claimItem())) {
      $data[] = $item->data ?? NULL;
      $this->queue()->deleteItem($item);
    }
    return $data;
  }

  /**
   * Processes a translation of the test node.
   */
  private function process(string $langcode): void {
    $this->container->get('plugin.manager.queue_worker')
      ->createInstance(DistrictGuessQueueWorker::ID)
      ->processItem(['entity_type' => 'node', 'entity_id' => (string) $this->node->id(), 'langcode' => $langcode]);
  }

  /**
   * Gets the stored row of a translation of the test node.
   *
   * @return array{district: int|null, hash: string}|null
   *   The row.
   */
  private function row(string $langcode): ?array {
    return $this->container->get(DistrictStorage::class)->get('node', (string) $this->node->id(), $langcode);
  }

  /**
   * Builds the row the worker stores for a text.
   *
   * @return array{district: int|null, hash: string}
   *   The row.
   */
  private static function expectedRow(?int $district, string $text): array {
    return ['district' => $district, 'hash' => hash('sha256', $text . DistrictGuesser::VERSION)];
  }

  /**
   * Marks every search index item as indexed.
   */
  private function setIndexed(): void {
    $this->container->get('database')->update('search_api_item')->fields(['status' => 0])->execute();
  }

  /**
   * Whether a translation of the test node waits for reindexing.
   */
  private function needsReindex(string $langcode): bool {
    return (bool) $this->container->get('database')->select('search_api_item', 'i')
      ->fields('i', ['status'])
      ->condition('item_id', 'entity:node/' . $this->node->id() . ':' . $langcode)
      ->execute()?->fetchField();
  }

  /**
   * Runs the command on an empty queue and returns its output.
   *
   * @param array<string, string> $options
   *   The options, keyed by option name with the leading dashes.
   */
  private function runCommand(array $options = []): string {
    $this->queue()->deleteQueue();
    $tester = new CommandTester(DistrictGuessCommand::create($this->container));
    $this->assertSame(Command::SUCCESS, $tester->execute($options));
    return trim($tester->getDisplay());
  }

  /**
   * Saves queue translations, the worker stores guesses, deletes clear rows.
   */
  public function testGuess(): void {
    $items = [
      ['entity_type' => 'node', 'entity_id' => (string) $this->node->id(), 'langcode' => 'fi'],
      ['entity_type' => 'node', 'entity_id' => (string) $this->node->id(), 'langcode' => 'sv'],
    ];
    $this->assertSame($items, $this->claimQueued());
    $this->assertTrue(Node::create(['type' => 'page', 'title' => 'Uusi'])->get('district')->isEmpty());
    // Caches the node with an empty district.
    $this->assertTrue(Node::load($this->node->id())?->get('district')->isEmpty());

    $this->setIndexed();
    $cache = $this->container->get('cache.default');
    $cache->set('page', 'Page', tags: $this->node->getCacheTagsToInvalidate());
    // No district is stored as NULL; unchanged from no row, so no refresh.
    $this->answers = ['Kallio' => 11, 'Berghäll' => fn (): ?int => NULL];
    $this->process('fi');
    $this->process('sv');
    $this->assertSame(self::expectedRow(11, 'Kallio'), $this->row('fi'));
    $node = Node::load($this->node->id());
    $this->assertInstanceOf(NodeInterface::class, $node);
    $this->assertSame(11, $node->get('district')->value);
    $this->assertSame(self::expectedRow(NULL, 'Berghäll'), $this->row('sv'));
    $this->assertTrue($node->getTranslation('sv')->get('district')->isEmpty());
    $this->assertFalse($cache->get('page'));
    $this->assertTrue($this->needsReindex('fi'));
    $this->assertFalse($this->needsReindex('sv'));

    $admin = $this->createUser([], NULL, TRUE);
    $this->assertFalse($node->get('district')->access('view', $admin));

    // An unchanged save queues nothing.
    $this->node->save();
    $this->assertSame([], $this->claimQueued());
    $this->assertSame(['fi:Kallio', 'sv:Berghäll'], $this->guessed);

    // A guess of a text that changed during it is not stored.
    $this->answers['Kamppi'] = function (): int {
      $this->node->setTitle('Vallila')->save();
      return 4;
    };
    $this->answers['Vallila'] = 22;
    $this->node->setTitle('Kamppi')->save();
    $this->assertSame([$items[0]], $this->claimQueued());
    $this->process('fi');
    $this->assertSame(self::expectedRow(11, 'Kallio'), $this->row('fi'));
    $this->setIndexed();
    $cache->set('page', 'Page', tags: $this->node->getCacheTagsToInvalidate());
    $this->process('fi');
    $this->assertSame(self::expectedRow(22, 'Vallila'), $this->row('fi'));
    $this->assertTrue($this->needsReindex('fi'));
    $this->assertFalse($cache->get('page'));

    // Only a changed district reindexes.
    $this->answers += ['Sörnäinen' => 22, 'Helsinki' => fn (): ?int => NULL];
    foreach (['Sörnäinen' => FALSE, 'Helsinki' => TRUE] as $title => $reindex) {
      $this->node->setTitle($title)->save();
      $this->setIndexed();
      $this->process('fi');
      $this->assertSame($reindex, $this->needsReindex('fi'), $title);
    }
    $this->assertSame(self::expectedRow(NULL, 'Helsinki'), $this->row('fi'));

    $this->node->removeTranslation('sv');
    $this->node->save();
    $this->assertNull($this->row('sv'));
    $this->assertNotNull($this->row('fi'));
    $this->node->delete();
    $this->assertNull($this->row('fi'));

    // A queued item of a deleted node only clears its row.
    $this->container->get(DistrictStorage::class)->set('node', (string) $this->node->id(), 'fi', 4, 'hash');
    $this->process('fi');
    $this->assertNull($this->row('fi'));
    $this->assertCount(6, $this->guessed);
  }

  /**
   * Errors suspend, delay or drop the item; hidden content is not guessed.
   */
  public function testErrors(): void {
    $cases = [
      [new TextServicesException('HTTP 401', 401), [SuspendQueueException::class, NULL]],
      [new TextServicesException('HTTP 403', 403), [SuspendQueueException::class, NULL]],
      [new TextServicesException('HTTP 404', 404), [SuspendQueueException::class, NULL]],
      [new TextServicesException('Invalid place-mentions response'), [DelayedRequeueException::class, 600]],
      [new TextServicesException('HTTP 503', 503), [DelayedRequeueException::class, 600]],
      [new WfsException('WFS'), [DelayedRequeueException::class, 600]],
    ];
    foreach ($cases as [$error, $expected]) {
      $this->answers['Kallio'] = $error;
      $thrown = NULL;
      try {
        $this->process('fi');
      }
      catch (SuspendQueueException | DelayedRequeueException $e) {
        $thrown = [$e::class, $e instanceof DelayedRequeueException ? $e->getDelay() : NULL];
      }
      $this->assertSame($expected, $thrown, $error->getMessage());
    }

    // Errors caused by the text store no district until the text changes.
    $storage = $this->container->get(DistrictStorage::class);
    foreach ([422, 400] as $code) {
      $storage->set('node', (string) $this->node->id(), 'fi', 4, 'hash');
      $this->setIndexed();
      $this->answers['Kallio'] = new TextServicesException("HTTP $code", $code);
      $this->process('fi');
      $this->assertSame(self::expectedRow(NULL, 'Kallio'), $this->row('fi'));
      $this->assertTrue($this->needsReindex('fi'));
      $this->assertTrue($this->logger->hasWarningThatPasses(fn (array $record): bool => $record['context']['@message'] === "HTTP $code"));
    }
    $this->process('fi');

    // Unpublishing queues the translation so that the worker clears its row.
    $storage->set('node', (string) $this->node->id(), 'fi', 4, 'hash');
    $this->claimQueued();
    $this->node->setUnpublished()->save();
    $this->assertSame([
      ['entity_type' => 'node', 'entity_id' => (string) $this->node->id(), 'langcode' => 'fi'],
    ], $this->claimQueued());
    $this->setIndexed();
    $this->process('fi');
    $this->assertNull($this->row('fi'));
    $this->assertTrue($this->needsReindex('fi'));
    $this->assertCount(8, $this->guessed);
  }

  /**
   * Only translations with new text are queued; no listener queues nothing.
   */
  public function testCommand(): void {
    $this->claimQueued();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Node::create(['type' => 'article', 'title' => 'Article'])->save();
    $this->assertSame([], $this->claimQueued());

    $this->assertSame('Queued 2 node translations.', $this->runCommand());
    $this->assertSame('Queued 2 node translations.', $this->runCommand(['--bundle' => 'page,other']));
    $this->assertSame('Queued 1 node translations.', $this->runCommand(['--langcode' => 'sv']));
    $this->assertSame([
      ['entity_type' => 'node', 'entity_id' => '1', 'langcode' => 'sv'],
    ], $this->claimQueued());

    $this->answers = ['Kallio' => 11, 'Berghäll' => 13];
    $this->process('fi');
    $this->process('sv');
    $this->assertSame('Queued 0 node translations.', $this->runCommand());

    $this->container->get('event_dispatcher')->removeListener(DistrictGuessInputEvent::class, $this->listener);
    $this->node->setTitle('Kamppi')->save();
    $this->assertSame([], $this->claimQueued());
  }

}
