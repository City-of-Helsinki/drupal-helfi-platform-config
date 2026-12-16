<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Drush\Commands;

use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\helfi_ai\District\DistrictGuesser;
use Drupal\helfi_ai\District\DistrictGuessRepository;
use Drupal\helfi_ai\District\DistrictGuessScheduler;
use Drupal\helfi_ai\District\GuessState;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Marks nodes for district guessing, for backfills and recomputing.
 *
 * Only marks rows: cron moves them to the queue, and the queue runner
 * guesses them.
 */
#[AsCommand(
  name: 'helfi:ai:district-guess',
  description: 'Mark node translations for district guessing (backfill, recompute, retry failed).',
)]
final class DistrictGuessCommand extends Command {

  use AutowireTrait;

  /**
   * Nodes loaded at a time.
   */
  private const int BATCH_SIZE = 50;

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly DistrictGuessScheduler $scheduler,
    private readonly DistrictGuessRepository $repository,
    #[Autowire(service: 'entity.memory_cache')]
    private readonly MemoryCacheInterface $memoryCache,
  ) {
    parent::__construct();
  }

  /**
   * Marks translations and prints how many.
   *
   * @return int
   *   The exit code.
   */
  public function __invoke(
    OutputInterface $output,
    #[Option(description: 'Comma-separated node bundles')]
    ?string $bundle = NULL,
    #[Option(description: 'Comma-separated node IDs')]
    ?string $nid = NULL,
    #[Option(description: 'Only this language')]
    ?string $langcode = NULL,
    #[Option(description: 'Only nodes changed since this date, e.g. 2025-01-01')]
    ?string $since = NULL,
    #[Option(description: 'Recompute guesses made with an older version')]
    bool $outdated = FALSE,
    #[Option(description: 'Retry translations whose guess failed')]
    bool $failed = FALSE,
    #[Option(description: 'Guess again even if the text has not changed')]
    bool $force = FALSE,
    #[Option(description: 'Only count, mark nothing')]
    bool $dryRun = FALSE,
    #[Option(description: 'Mark at most this many translations')]
    ?int $limit = NULL,
  ): int {
    if (!$this->scheduler->hasSubscribers()) {
      $output->writeln('<error>No module subscribes to DistrictGuessInputEvent, so nothing would be guessed.</error>');
      return self::FAILURE;
    }
    if ($outdated && $failed) {
      $output->writeln('<error>Use --outdated and --failed separately.</error>');
      return self::FAILURE;
    }
    if (($outdated || $failed) && ($bundle !== NULL || $nid !== NULL || $since !== NULL)) {
      $output->writeln('<error>--outdated and --failed cannot be combined with --bundle, --nid or --since.</error>');
      return self::FAILURE;
    }

    if ($outdated || $failed) {
      $keys = $this->repository->findKeys(
        $failed ? GuessState::Failed : GuessState::Ready,
        $outdated ? DistrictGuesser::VERSION : NULL,
        $langcode,
        $limit,
      );
      if (!$dryRun) {
        foreach ($keys as $key) {
          // A failed row is retried even if its text has not changed.
          $this->repository->markPending($key['entity_type'], $key['entity_id'], $key['langcode'], $failed || $force);
        }
      }
      $this->report($output, count($keys), $dryRun);
      return self::SUCCESS;
    }

    $query = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(FALSE)
      ->sort('nid');
    if ($bundle !== NULL) {
      $query->condition('type', self::split($bundle), 'IN');
    }
    if ($nid !== NULL) {
      $query->condition('nid', self::split($nid), 'IN');
    }
    if ($since !== NULL) {
      $timestamp = strtotime($since);
      if ($timestamp === FALSE) {
        $output->writeln("<error>Invalid date: $since</error>");
        return self::FAILURE;
      }
      $query->condition('changed', $timestamp, '>=');
    }

    $count = 0;
    $storage = $this->entityTypeManager->getStorage('node');
    foreach (array_chunk($query->execute(), self::BATCH_SIZE) as $ids) {
      foreach ($storage->loadMultiple($ids) as $node) {
        if (!$node instanceof ContentEntityInterface) {
          continue;
        }
        $langcodes = $langcode !== NULL ? [$langcode] : array_keys($node->getTranslationLanguages());
        foreach ($langcodes as $code) {
          if ($limit !== NULL && $count >= $limit) {
            break 3;
          }
          if (!$node->hasTranslation($code)) {
            continue;
          }
          if (!$dryRun) {
            $this->repository->markPending('node', (string) $node->id(), (string) $code, $force);
          }
          $count++;
        }
      }
      // Keep memory flat on large backfills.
      $this->memoryCache->deleteAll();
    }
    $this->report($output, $count, $dryRun);

    return self::SUCCESS;
  }

  /**
   * Prints the result.
   *
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   The output.
   * @param int $count
   *   The number of translations.
   * @param bool $dryRun
   *   Whether nothing was marked.
   */
  private function report(OutputInterface $output, int $count, bool $dryRun): void {
    $output->writeln($dryRun
      ? "$count translations would be marked for district guessing."
      : "$count translations marked for district guessing. Cron moves them to the queue; the queue runner guesses them.");
  }

  /**
   * Splits a comma-separated option.
   *
   * @param string $value
   *   The option value.
   *
   * @return list<string>
   *   The values.
   */
  private static function split(string $value): array {
    return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v) => $v !== ''));
  }

}
