<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\helfi_ai\TextServices\TextServicesException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Guesses the district of one claimed entity translation.
 *
 * Never saves the entity: the result goes to the guess table only.
 */
class DistrictGuessProcessor {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'entity.memory_cache')]
    private readonly MemoryCacheInterface $memoryCache,
    private readonly DistrictGuessScheduler $scheduler,
    private readonly DistrictGuesser $guesser,
    private readonly DistrictGuessRepository $repository,
    private readonly DistrictGuessIndexer $indexer,
    private readonly ConfigFactoryInterface $configFactory,
    #[Autowire(service: 'logger.channel.helfi_ai')]
    private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * Processes a claimed item.
   *
   * Temporary failures are retried by cron after a back-off; permanent ones
   * mark the row failed.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The claimed item.
   *
   * @throws \Drupal\Core\Queue\SuspendQueueException
   *   When Text Services cannot be used at all, e.g. the API key is missing.
   *   The row is left for a later run, and the attempt is not counted.
   */
  public function process(DistrictGuessItem $item): void {
    // Checked before the claim is renewed, so the item stays valid for the
    // next run.
    if (!$this->configFactory->get('helfi_ai.settings')->get('text_services.api_key')) {
      throw new SuspendQueueException('The Helfi Text Services API key is not set.');
    }

    // The row was edited, deleted or claimed again since this item was
    // queued: a newer item handles it.
    $item = $this->repository->begin($item);
    if (!$item) {
      return;
    }

    $hash = NULL;
    try {
      $this->resetCaches();

      $translation = $this->loadTranslation($item);
      if (!$translation) {
        $this->repository->deleteClaimed($item);
        return;
      }

      $text = $this->scheduler->buildInput($translation);
      if ($text === NULL) {
        // Not wanted anymore, e.g. unpublished: clear the old guess.
        if ($this->repository->markSkipped($item)) {
          $this->indexer->refresh($translation);
        }
        return;
      }

      $hash = DistrictGuessScheduler::hash($text);
      $record = $this->repository->load($item->entityType, $item->entityId, $item->langcode);

      if ($record?->inputHash === $hash && $record->version === DistrictGuesser::VERSION) {
        $this->repository->markReady($item);
        return;
      }
      if ($record?->failedHash === $hash) {
        $this->repository->markFailed($item, $hash, $record->message ?? 'Failed earlier with the same text.');
        return;
      }

      $guess = $this->guesser->guess($text, $item->langcode);

      if (!$this->repository->complete($item, $guess, $hash)) {
        $this->logger->debug('Discarded an outdated district guess of @type @id (@langcode).', [
          '@type' => $item->entityType,
          '@id' => $item->entityId,
          '@langcode' => $item->langcode,
        ]);
        return;
      }
      $this->indexer->refresh($translation);
    }
    catch (TextServicesException $e) {
      $status = (int) $e->getCode();
      if (in_array($status, [401, 403], TRUE)) {
        $this->repository->release($item);
        throw new SuspendQueueException($e->getMessage(), previous: $e);
      }
      // Only these depend on the text, so retrying it cannot help. Other
      // errors, such as a missing endpoint, are retried.
      $permanent = in_array($status, [400, 413, 422], TRUE);
      $this->fail($item, $hash, $e, $permanent);
    }
    catch (\Throwable $e) {
      // Includes errors from the subscribers and from loading the entity, so
      // a translation that always fails ends up failed.
      $this->fail($item, $hash, $e, FALSE);
    }
  }

  /**
   * Clears per-process caches that a long-lived queue runner would keep.
   *
   * Referenced entities and access results may have changed since the
   * runner started, and the text must be built from current content as the
   * anonymous user currently sees it.
   */
  private function resetCaches(): void {
    $this->memoryCache->deleteAll();
    foreach ($this->entityTypeManager->getDefinitions() as $definition) {
      if ($this->entityTypeManager->hasHandler($definition->id(), 'access')) {
        $this->entityTypeManager->getAccessControlHandler($definition->id())->resetCache();
      }
    }
  }

  /**
   * Loads the current default revision of the claimed translation.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The claimed item.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface|null
   *   The translation, or NULL when it no longer exists.
   */
  private function loadTranslation(DistrictGuessItem $item): ?ContentEntityInterface {
    // The queue runner is long-lived, so skip the static cache.
    $entity = $this->entityTypeManager->getStorage($item->entityType)->loadUnchanged($item->entityId);
    if (!$entity instanceof ContentEntityInterface || !$entity->hasTranslation($item->langcode)) {
      return NULL;
    }
    return $entity->getTranslation($item->langcode);
  }

  /**
   * Records a failed guess.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The claimed item.
   * @param string|null $hash
   *   Hash of the text, or NULL if it was not built.
   * @param \Throwable $e
   *   The error.
   * @param bool $permanent
   *   Whether retrying cannot help.
   */
  private function fail(DistrictGuessItem $item, ?string $hash, \Throwable $e, bool $permanent): void {
    // Includes this attempt, counted when it began.
    $attempts = $this->repository->load($item->entityType, $item->entityId, $item->langcode)->attempts ?? 0;
    // Text Services and WFS exceptions are built from the HTTP status and the
    // API error only.
    $message = sprintf('%s: %s', (new \ReflectionClass($e))->getShortName(), $e->getMessage());
    $permanent = $permanent || $attempts >= DistrictGuessRepository::MAX_ATTEMPTS;

    if ($permanent) {
      $this->repository->markFailed($item, $hash, $message);
    }
    else {
      $this->repository->recordFailure($item, $message);
    }
    $this->logger->error('District guess of @type @id (@langcode) failed@permanently: @message', [
      '@type' => $item->entityType,
      '@id' => $item->entityId,
      '@langcode' => $item->langcode,
      '@permanently' => $permanent ? ' permanently' : '',
      '@message' => $message,
    ]);
  }

}
