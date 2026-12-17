<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Drush\Commands;

use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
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
    $error = $this->validate($bundle, $nid, $since, $outdated, $failed);
    if ($error !== NULL) {
      $output->writeln("<error>$error</error>");
      return self::FAILURE;
    }

    $count = $outdated || $failed
      ? $this->markByState($outdated, $failed, $force, $langcode, $limit, $dryRun)
      : $this->markNodes($this->nodeIds($bundle, $nid, $since), $langcode, $limit, $force, $dryRun);
    $this->report($output, $count, $dryRun);

    return self::SUCCESS;
  }

  /**
   * Validates the options.
   *
   * @param string|null $bundle
   *   The --bundle option.
   * @param string|null $nid
   *   The --nid option.
   * @param string|null $since
   *   The --since option.
   * @param bool $outdated
   *   The --outdated option.
   * @param bool $failed
   *   The --failed option.
   *
   * @return string|null
   *   An error message, or NULL when the options are valid.
   */
  private function validate(?string $bundle, ?string $nid, ?string $since, bool $outdated, bool $failed): ?string {
    if (!$this->scheduler->hasSubscribers()) {
      return 'No module subscribes to DistrictGuessInputEvent, so nothing would be guessed.';
    }
    if ($outdated && $failed) {
      return 'Use --outdated and --failed separately.';
    }
    if (($outdated || $failed) && ($bundle !== NULL || $nid !== NULL || $since !== NULL)) {
      return '--outdated and --failed cannot be combined with --bundle, --nid or --since.';
    }
    if ($since !== NULL && strtotime($since) === FALSE) {
      return "Invalid date: $since";
    }
    return NULL;
  }

  /**
   * Marks existing rows that are outdated or failed.
   *
   * @param bool $outdated
   *   Whether to mark guesses made with an older version.
   * @param bool $failed
   *   Whether to mark failed guesses.
   * @param bool $force
   *   Whether to guess again even if the text has not changed.
   * @param string|null $langcode
   *   Only this language, or NULL for all.
   * @param int|null $limit
   *   The maximum number of translations, or NULL for no limit.
   * @param bool $dryRun
   *   Whether to only count.
   *
   * @return int
   *   The number of translations.
   */
  private function markByState(bool $outdated, bool $failed, bool $force, ?string $langcode, ?int $limit, bool $dryRun): int {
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
    return count($keys);
  }

  /**
   * Gets the IDs of the nodes to mark.
   *
   * @param string|null $bundle
   *   Comma-separated bundles, or NULL for all.
   * @param string|null $nid
   *   Comma-separated node IDs, or NULL for all.
   * @param string|null $since
   *   A date; only nodes changed since then. NULL for all.
   *
   * @return array<int|string>
   *   The node IDs.
   */
  private function nodeIds(?string $bundle, ?string $nid, ?string $since): array {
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
      $query->condition('changed', (int) strtotime($since), '>=');
    }
    return $query->execute();
  }

  /**
   * Marks the translations of nodes.
   *
   * @param array<int|string> $ids
   *   The node IDs.
   * @param string|null $langcode
   *   Only this language, or NULL for all.
   * @param int|null $limit
   *   The maximum number of translations, or NULL for no limit.
   * @param bool $force
   *   Whether to guess again even if the text has not changed.
   * @param bool $dryRun
   *   Whether to only count.
   *
   * @return int
   *   The number of translations.
   */
  private function markNodes(array $ids, ?string $langcode, ?int $limit, bool $force, bool $dryRun): int {
    $count = 0;
    $storage = $this->entityTypeManager->getStorage('node');
    foreach (array_chunk($ids, self::BATCH_SIZE) as $chunk) {
      foreach ($storage->loadMultiple($chunk) as $node) {
        foreach ($this->langcodes($node, $langcode) as $code) {
          if ($limit !== NULL && $count >= $limit) {
            return $count;
          }
          if (!$dryRun) {
            $this->repository->markPending('node', (string) $node->id(), $code, $force);
          }
          $count++;
        }
      }
      // Keep memory flat on large backfills.
      $this->memoryCache->deleteAll();
    }
    return $count;
  }

  /**
   * Gets the translations of a node to mark.
   *
   * @param \Drupal\Core\Entity\EntityInterface $node
   *   The node.
   * @param string|null $langcode
   *   Only this language, or NULL for all.
   *
   * @return list<string>
   *   The language codes.
   */
  private function langcodes(EntityInterface $node, ?string $langcode): array {
    if (!$node instanceof ContentEntityInterface) {
      return [];
    }
    if ($langcode === NULL) {
      return array_map('strval', array_keys($node->getTranslationLanguages()));
    }
    return $node->hasTranslation($langcode) ? [$langcode] : [];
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
