<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Event;

use Drupal\Core\Entity\ContentEntityInterface;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Asks for the text a node translation's district is guessed from.
 *
 * Guessing is off until a module subscribes. Dispatched on node save and in
 * the queue worker; leave the text unset for content that is not guessed.
 */
final class DistrictGuessInputEvent extends Event {

  /**
   * The text to guess from, or NULL to skip the translation.
   */
  public ?string $text = NULL;

  public function __construct(
    public readonly ContentEntityInterface $entity,
  ) {
  }

}
