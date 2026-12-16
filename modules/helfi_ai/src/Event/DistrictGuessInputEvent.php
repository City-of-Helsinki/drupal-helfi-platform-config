<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Event;

use Drupal\Core\Entity\ContentEntityInterface;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Asks which text of an entity translation the district is guessed from.
 *
 * District guessing is off until a module subscribes to this event: an
 * instance decides which content is guessed and from which text.
 *
 * The event is dispatched in the background, as the anonymous user, right
 * before the text is sent for guessing. It is not dispatched for translations
 * that the anonymous user cannot view. A subscriber sets the text, for
 * example the rendered title and body, and leaves out parts that anonymous
 * users do not see, because reading field values does not check access. If no
 * subscriber sets a text, the translation is not guessed and its earlier
 * guess is removed. Leave the text unset for confidential content and for
 * unwanted bundles.
 */
final class DistrictGuessInputEvent extends Event {

  /**
   * The text to guess from.
   */
  private ?string $text = NULL;

  /**
   * Constructs a new instance.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity translation.
   */
  public function __construct(
    public readonly ContentEntityInterface $entity,
  ) {
  }

  /**
   * Sets the text to guess from.
   *
   * @param string|null $text
   *   Plain text, or NULL to not guess this translation.
   *
   * @return $this
   *   The event.
   */
  public function setText(?string $text): self {
    $this->text = $text;
    return $this;
  }

  /**
   * Gets the text to guess from.
   *
   * @return string|null
   *   The text, or NULL.
   */
  public function getText(): ?string {
    return $this->text;
  }

}
