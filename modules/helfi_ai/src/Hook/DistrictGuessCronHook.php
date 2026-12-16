<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Hook;

use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Queue\QueueFactory;
use Drupal\helfi_ai\District\DistrictGuessRepository;
use Drupal\helfi_ai\Plugin\QueueWorker\DistrictGuessQueueWorker;

/**
 * Moves translations waiting for a district guess to the queue.
 */
class DistrictGuessCronHook {

  use AutowireTrait;

  /**
   * The maximum number of queued items.
   */
  public const int BATCH_SIZE = 50;

  public function __construct(
    private readonly DistrictGuessRepository $repository,
    private readonly QueueFactory $queueFactory,
  ) {
  }

  /**
   * Implements hook_cron().
   *
   * The queue has no cron time: a guess takes up to a minute, so a separate
   * queue runner processes it.
   */
  #[Hook('cron')]
  public function cron(): void {
    $queue = $this->queueFactory->get(DistrictGuessQueueWorker::class);
    $limit = self::BATCH_SIZE - $queue->numberOfItems();
    if ($limit <= 0) {
      return;
    }
    foreach ($this->repository->claim($limit) as $item) {
      $queue->createItem($item);
    }
  }

}
