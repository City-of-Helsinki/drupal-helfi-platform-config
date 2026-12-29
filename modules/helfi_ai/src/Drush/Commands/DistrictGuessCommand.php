<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\helfi_ai\District\DistrictInput;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Queues node translations whose district guess is missing or outdated.
 */
#[AsCommand(
  name: 'helfi:ai:district-guess',
  description: 'Queue node translations whose district guess is missing or outdated.',
)]
final class DistrictGuessCommand extends Command {

  use AutowireTrait;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly DistrictInput $input,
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
    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->sort('nid');
    if ($bundle !== NULL) {
      $query->condition('type', explode(',', $bundle), 'IN');
    }
    if ($langcode !== NULL) {
      $query->condition('langcode', $langcode);
    }

    $queued = 0;
    $storage = $this->entityTypeManager->getStorage('node');
    foreach (array_chunk($query->execute(), 50) as $ids) {
      foreach ($storage->loadMultiple($ids) as $node) {
        $queued += $this->input->queue($node, $langcode);
      }
      $storage->resetCache($ids);
    }
    $output->writeln(sprintf('Queued %d node translations.', $queued));

    return self::SUCCESS;
  }

}
