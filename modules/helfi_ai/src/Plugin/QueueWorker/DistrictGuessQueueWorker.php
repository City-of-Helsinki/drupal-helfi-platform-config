<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Plugin\QueueWorker;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Cache\MemoryCache\MemoryCacheInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helfi_ai\District\DistrictGuesser;
use Drupal\helfi_ai\District\DistrictStorage;
use Drupal\helfi_ai\District\WfsException;
use Drupal\helfi_ai\Event\DistrictGuessInputEvent;
use Drupal\helfi_ai\TextServices\TextServicesException;
use Drupal\search_api\Plugin\search_api\datasource\ContentEntityTrackingManager;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Guesses the district of one entity translation; never saves the entity.
 *
 * Not run on cron because a guess can take a minute: run it with
 * "drush queue:run helfi_ai_district_guess --lease-time=600".
 */
#[QueueWorker(
  id: self::ID,
  title: new TranslatableMarkup('District guess queue', [], ['context' => 'Helfi AI']),
)]
final class DistrictGuessQueueWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public const string ID = 'helfi_ai_district_guess';

  /**
   * Seconds to wait before retrying after a temporary error.
   */
  private const int RETRY_DELAY = 600;

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, mixed> $configuration
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'entity.memory_cache')] protected readonly MemoryCacheInterface $memoryCache,
    protected readonly EventDispatcherInterface $eventDispatcher,
    protected readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    protected readonly DistrictGuesser $guesser,
    protected readonly DistrictStorage $storage,
    #[Autowire(service: 'logger.channel.helfi_ai')] protected readonly LoggerInterface $logger,
    #[Autowire(service: 'search_api.entity_datasource.tracking_manager')] protected readonly ?ContentEntityTrackingManager $trackingManager = NULL,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @param array{entity_type: string, entity_id: string, langcode: string} $data
   *   The translation to guess.
   */
  public function processItem(mixed $data): void {
    ['entity_type' => $type, 'entity_id' => $id, 'langcode' => $langcode] = $data;

    $translation = $this->load($type, $id, $langcode);
    if (!$translation) {
      $this->storage->delete($type, $id, $langcode);
      return;
    }
    $input = $this->input($translation);
    $row = $this->storage->get($type, $id, $langcode);

    if ($input === NULL) {
      $this->storage->delete($type, $id, $langcode);
      if (($row['district'] ?? NULL) !== NULL) {
        $this->refresh($translation);
      }
      return;
    }
    if ($row && $row['hash'] === $input[1]) {
      return;
    }

    try {
      $district = $this->guesser->guess($input[0], $langcode);
    }
    catch (TextServicesException | WfsException $e) {
      $this->logger->warning('District guess of @type @id (@langcode) failed: @message', [
        '@type' => $type,
        '@id' => $id,
        '@langcode' => $langcode,
        '@message' => $e->getMessage(),
      ]);
      $code = $e->getCode();
      // An invalid key or a removed service fails every item, so stop the run.
      if (in_array($code, [401, 403, 404], TRUE)) {
        throw new SuspendQueueException($e->getMessage(), previous: $e);
      }
      // These depend on the text, so retrying cannot help: store no district
      // until the text changes.
      if (!in_array($code, [400, 413, 422], TRUE)) {
        throw new DelayedRequeueException(self::RETRY_DELAY, $e->getMessage(), previous: $e);
      }
      $district = NULL;
    }

    // If the text changed during the guess, the save that changed it has
    // queued a newer item.
    $translation = $this->load($type, $id, $langcode);
    if (!$translation || ($this->input($translation)[1] ?? NULL) !== $input[1]) {
      return;
    }
    $this->storage->set($type, $id, $langcode, $district, $input[1]);

    if ($district !== ($row['district'] ?? NULL)) {
      $this->refresh($translation);
    }
  }

  /**
   * Loads the current translation, bypassing the runner's static caches.
   *
   * @param string $type
   *   The entity type ID.
   * @param string $id
   *   The entity ID.
   * @param string $langcode
   *   The language code.
   *
   * @return \Drupal\Core\Entity\ContentEntityInterface|null
   *   The translation, or NULL if it no longer exists.
   */
  private function load(string $type, string $id, string $langcode): ?ContentEntityInterface {
    // The runner is long-lived: referenced entities and access results may
    // have changed since they were cached.
    $this->memoryCache->deleteAll();
    $this->entityTypeManager->getAccessControlHandler($type)->resetCache();

    $entity = $this->entityTypeManager->getStorage($type)->load($id);
    if (!$entity instanceof ContentEntityInterface || !$entity->hasTranslation($langcode)) {
      return NULL;
    }
    return $entity->getTranslation($langcode);
  }

  /**
   * Builds the text of a translation and its hash.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $translation
   *   The translation.
   *
   * @return array{string, string}|null
   *   The text and its hash, or NULL when the translation is not guessed.
   */
  private function input(ContentEntityInterface $translation): ?array {
    if (!$translation->access('view', new AnonymousUserSession())) {
      return NULL;
    }
    $event = $this->eventDispatcher->dispatch(new DistrictGuessInputEvent($translation));
    $text = trim((string) $event->text);

    return $text === '' ? NULL : [$text, hash('sha256', $text . DistrictGuesser::VERSION)];
  }

  /**
   * Invalidates caches and reindexes the translation after a change.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $translation
   *   The translation.
   */
  private function refresh(ContentEntityInterface $translation): void {
    $type = $translation->getEntityTypeId();
    $id = (string) $translation->id();
    $this->cacheTagsInvalidator->invalidateTags($translation->getCacheTagsToInvalidate());

    foreach ($this->trackingManager?->getIndexesForEntity($translation) ?? [] as $index) {
      $index->trackItemsUpdated('entity:' . $type, [$id . ':' . $translation->language()->getId()]);
    }
  }

}
