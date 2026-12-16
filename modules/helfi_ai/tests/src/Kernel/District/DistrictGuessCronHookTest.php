<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Kernel\District;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Queue\QueueInterface;
use Drupal\helfi_ai\District\DistrictGuessItem;
use Drupal\helfi_ai\District\DistrictGuessRepository;
use Drupal\helfi_ai\District\GuessState;
use Drupal\helfi_ai\Hook\DistrictGuessCronHook;
use Drupal\helfi_ai\Plugin\QueueWorker\DistrictGuessQueueWorker;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Tests that cron moves pending district guesses to the queue.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuessCronHook::class)]
#[UsesClass(DistrictGuessRepository::class)]
#[UsesClass(DistrictGuessItem::class)]
#[RunTestsInSeparateProcesses]
class DistrictGuessCronHookTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'ckeditor5',
    'editor',
    'helfi_platform_config',
    'diff',
    'helfi_api_base',
    'config_rewrite',
    'node',
    'language',
    'helfi_ckeditor',
    'helfi_ai',
  ];

  /**
   * The current time returned by the time service.
   */
  private int $now = 1_800_000_000;

  /**
   * The repository.
   */
  private DistrictGuessRepository $repository;

  /**
   * The district guess queue.
   */
  private QueueInterface $queue;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('helfi_ai', [DistrictGuessRepository::TABLE]);

    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(fn (): int => $this->now);
    $this->container->set('datetime.time', $time);

    $this->repository = $this->container->get(DistrictGuessRepository::class);
    $this->queue = $this->container->get('queue')->get(DistrictGuessQueueWorker::class);
    $this->queue->createQueue();
  }

  /**
   * Runs the cron hooks of helfi_ai.
   */
  private function runCron(): void {
    $this->container->get('module_handler')->invoke('helfi_ai', 'cron');
  }

  /**
   * Marks node translations pending.
   *
   * @param int $count
   *   The number of rows.
   */
  private function createPendingRows(int $count): void {
    for ($i = 1; $i <= $count; $i++) {
      $this->repository->markPending('node', (string) $i, 'fi');
    }
  }

  /**
   * Counts the rows in a state.
   *
   * @param \Drupal\helfi_ai\District\GuessState $state
   *   The state.
   *
   * @return int
   *   The number of rows.
   */
  private function countRows(GuessState $state): int {
    return count($this->repository->findKeys($state));
  }

  /**
   * Fills the queue with unrelated items.
   *
   * @param int $count
   *   The number of items.
   */
  private function fillQueue(int $count): void {
    for ($i = 0; $i < $count; $i++) {
      $this->queue->createItem(['filler' => $i]);
    }
  }

  /**
   * Cron claims up to the free room in the queue and queues the items.
   */
  public function testClaimsUpToFreeRoom(): void {
    $this->createPendingRows(3);
    $this->fillQueue(DistrictGuessCronHook::BATCH_SIZE - 2);

    $this->runCron();

    $this->assertSame(DistrictGuessCronHook::BATCH_SIZE, $this->queue->numberOfItems());
    $this->assertSame(2, $this->countRows(GuessState::Processing));
    $this->assertSame(1, $this->countRows(GuessState::Pending));

    // Skip the filler items and check the queued items.
    $items = [];
    while (is_object($queued = $this->queue->claimItem())) {
      $this->queue->deleteItem($queued);
      $data = $queued->data ?? NULL;
      if ($data instanceof DistrictGuessItem) {
        $items[] = $data;
      }
    }
    $this->assertCount(2, $items);
    foreach ($items as $item) {
      $this->assertSame('node', $item->entityType);
      $this->assertSame('fi', $item->langcode);

      // The item carries the claim of the row, so the worker can store
      // the result.
      $record = $this->repository->load('node', $item->entityId, 'fi');
      $this->assertNotNull($record);
      $this->assertSame(GuessState::Processing, $record->state);
      $this->assertSame($record->changed, $item->claim);
    }
  }

  /**
   * Cron claims at most a batch into an empty queue.
   */
  public function testClaimsAtMostBatch(): void {
    $this->createPendingRows(DistrictGuessCronHook::BATCH_SIZE + 5);

    $this->runCron();

    $this->assertSame(DistrictGuessCronHook::BATCH_SIZE, $this->queue->numberOfItems());
    $this->assertSame(DistrictGuessCronHook::BATCH_SIZE, $this->countRows(GuessState::Processing));
    $this->assertSame(5, $this->countRows(GuessState::Pending));
  }

  /**
   * Cron claims nothing when the queue is full.
   */
  public function testFullQueueClaimsNothing(): void {
    $this->createPendingRows(3);
    $this->fillQueue(DistrictGuessCronHook::BATCH_SIZE);

    $this->runCron();

    $this->assertSame(DistrictGuessCronHook::BATCH_SIZE, $this->queue->numberOfItems());
    $this->assertSame(3, $this->countRows(GuessState::Pending));
    $this->assertSame(0, $this->countRows(GuessState::Processing));
  }

  /**
   * Cron queues again a guess whose queue item was lost.
   *
   * A row stays in processing when its queue item is gone, for example after
   * the runner crashed. Once it is older than the stale window, cron claims
   * it again. The attempts are counted when a guess starts, so waiting
   * does not count as one.
   */
  public function testRequeuesStaleProcessingRow(): void {
    $database = $this->container->get('database');
    $database->insert(DistrictGuessRepository::TABLE)
      ->fields([
        'entity_type' => 'node',
        'entity_id' => '1',
        'langcode' => 'fi',
        'state' => GuessState::Processing->value,
        'attempts' => 1,
        'changed' => $this->now - DistrictGuessRepository::STALE_WINDOW - 1,
      ])
      ->execute();
    // A row still within the stale window is left to its running guess.
    $database->insert(DistrictGuessRepository::TABLE)
      ->fields([
        'entity_type' => 'node',
        'entity_id' => '2',
        'langcode' => 'fi',
        'state' => GuessState::Processing->value,
        'attempts' => 0,
        'changed' => $this->now - DistrictGuessRepository::STALE_WINDOW,
      ])
      ->execute();
    $this->assertSame(0, $this->queue->numberOfItems());

    $this->runCron();

    $this->assertSame(1, $this->queue->numberOfItems());
    $queued = $this->queue->claimItem();
    $this->assertIsObject($queued);
    $this->assertEquals(new DistrictGuessItem('node', '1', 'fi', $this->now), $queued->data ?? NULL);

    $record = $this->repository->load('node', '1', 'fi');
    $this->assertNotNull($record);
    $this->assertSame(GuessState::Processing, $record->state);
    $this->assertSame(1, $record->attempts);
    $this->assertSame($this->now, $record->changed);
    $this->assertSame('The guess did not finish.', $record->message);

    $record = $this->repository->load('node', '2', 'fi');
    $this->assertNotNull($record);
    $this->assertSame(0, $record->attempts);
    $this->assertSame($this->now - DistrictGuessRepository::STALE_WINDOW, $record->changed);
    $this->assertNull($record->message);
  }

}
