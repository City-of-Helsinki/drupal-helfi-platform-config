<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helfi_ai\District\DistrictGuessItem;
use Drupal\helfi_ai\District\DistrictGuessProcessor;

/**
 * Guesses the district of one entity translation.
 *
 * Not run on cron: a guess can take a minute. Run it with a lease longer than
 * the slowest guess, e.g. "drush queue:run --lease-time=600", so a second
 * runner never takes the same item.
 */
#[QueueWorker(
  id: self::class,
  title: new TranslatableMarkup('District guess queue', [], ['context' => 'Helfi AI']),
)]
final class DistrictGuessQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, mixed> $configuration
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly DistrictGuessProcessor $processor,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public function processItem(mixed $data): void {
    if (!$data instanceof DistrictGuessItem) {
      return;
    }
    // Retries are tracked in the guess table, so the item always completes
    // unless the whole queue must stop.
    $this->processor->process($data);
  }

}
