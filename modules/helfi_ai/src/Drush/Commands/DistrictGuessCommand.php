<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\helfi_ai\Plugin\QueueWorker\DistrictGuessQueueWorker;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Queues node translations for a district guess, for backfills.
 */
#[AsCommand(
  name: 'helfi:ai:district-guess',
  description: 'Queue node translations for a district guess.',
)]
final class DistrictGuessCommand extends Command {

  use AutowireTrait;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly QueueFactory $queueFactory,
  ) {
    parent::__construct();
  }

  /**
   * Queues the translations and prints how many.
   *
   * @return int
   *   The exit code.
   */
  public function __invoke(
    OutputInterface $output,
    #[Option(description: 'Comma-separated node bundles')]
    ?string $bundle = NULL,
    #[Option(description: 'Only this language')]
    ?string $langcode = NULL,
  ): int {
    // Grouping by langcode gives one row per translation without loading nodes.
    $query = $this->entityTypeManager->getStorage('node')->getAggregateQuery()
      ->accessCheck(FALSE)
      ->groupBy('nid')
      ->groupBy('langcode')
      ->sort('nid');
    if ($bundle !== NULL) {
      $query->condition('type', explode(',', $bundle), 'IN');
    }
    if ($langcode !== NULL) {
      $query->condition('langcode', $langcode);
    }
    /** @var list<array{nid: int|string, langcode: string}> $rows */
    $rows = $query->execute();

    $queue = $this->queueFactory->get(DistrictGuessQueueWorker::ID);
    foreach ($rows as $row) {
      $queue->createItem([
        'entity_type' => 'node',
        'entity_id' => (string) $row['nid'],
        'langcode' => $row['langcode'],
      ]);
    }
    $output->writeln(sprintf('Queued %d node translations.', count($rows)));

    return self::SUCCESS;
  }

}
