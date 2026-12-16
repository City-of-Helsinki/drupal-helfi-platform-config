<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\helfi_ai\Event\DistrictGuessInputEvent;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Decides what is guessed, and from which text.
 */
class DistrictGuessScheduler {

  public function __construct(
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly AccountSwitcherInterface $accountSwitcher,
  ) {
  }

  /**
   * Checks whether any module wants districts guessed.
   *
   * @return bool
   *   TRUE when the input event has subscribers.
   */
  public function hasSubscribers(): bool {
    return $this->eventDispatcher->hasListeners(DistrictGuessInputEvent::class);
  }

  /**
   * Builds the text to guess from.
   *
   * Content that anonymous users cannot view is skipped. The subscribers run
   * as the anonymous user and must still leave out the parts of the content
   * that are not shown to anonymous users.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $translation
   *   The entity translation.
   *
   * @return string|null
   *   The text, or NULL when the translation is not guessed.
   */
  public function buildInput(ContentEntityInterface $translation): ?string {
    $anonymous = new AnonymousUserSession();
    if (!$translation->access('view', $anonymous)) {
      return NULL;
    }
    $event = new DistrictGuessInputEvent($translation);

    $this->accountSwitcher->switchTo($anonymous);
    try {
      $this->eventDispatcher->dispatch($event);
    }
    finally {
      $this->accountSwitcher->switchBack();
    }

    $text = trim((string) $event->getText());
    return $text === '' ? NULL : $text;
  }

  /**
   * Hashes a text, to detect whether it has changed.
   *
   * @param string $text
   *   The text.
   *
   * @return string
   *   The hash.
   */
  public static function hash(string $text): string {
    return hash('sha256', $text);
  }

}
