<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\helfi_ai\Event\DistrictGuessInputEvent;
use Drupal\helfi_ai\Plugin\QueueWorker\DistrictGuessQueueWorker;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Builds the text of a translation and queues the ones whose guess is outdated.
 */
class DistrictInput {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly QueueFactory $queueFactory,
    private readonly DistrictStorage $storage,
  ) {}

  /**
   * Builds the text of a translation and its hash.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $translation
   *   The translation.
   *
   * @return array{string, string}|null
   *   The text and its hash, or NULL when the translation is not guessed.
   */
  public function build(ContentEntityInterface $translation): ?array {
    if (!$translation->access('view', new AnonymousUserSession())) {
      return NULL;
    }
    $event = $this->eventDispatcher->dispatch(new DistrictGuessInputEvent($translation));
    $text = trim((string) $event->text);

    return $text === '' ? NULL : [$text, hash('sha256', $text . DistrictGuesser::VERSION)];
  }

  /**
   * Queues the translations whose text no longer matches the stored guess.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   * @param string|null $langcode
   *   Only this translation, or NULL for all.
   *
   * @return int
   *   The number of queued translations.
   */
  public function queue(ContentEntityInterface $entity, ?string $langcode = NULL): int {
    // Guessing is off until an instance subscribes to the input event.
    if (!$this->eventDispatcher->hasListeners(DistrictGuessInputEvent::class)) {
      return 0;
    }
    $type = $entity->getEntityTypeId();
    $id = (string) $entity->id();
    // Access may have changed in this request, e.g. by publishing.
    $this->entityTypeManager->getAccessControlHandler($type)->resetCache();

    $queued = 0;
    $langcodes = $langcode === NULL ? array_keys($entity->getTranslationLanguages()) : [$langcode];
    foreach ($langcodes as $code) {
      if (!$entity->hasTranslation($code)) {
        continue;
      }
      $input = $this->build($entity->getTranslation($code));
      $row = $this->storage->get($type, $id, $code);
      // The worker guesses changed text and removes rows that have no text.
      $unchanged = $input === NULL ? $row === NULL : $row !== NULL && $row['hash'] === $input[1];
      if ($unchanged) {
        continue;
      }
      $this->queueFactory->get(DistrictGuessQueueWorker::ID)
        ->createItem(['entity_type' => $type, 'entity_id' => $id, 'langcode' => $code]);
      $queued++;
    }
    return $queued;
  }

}
