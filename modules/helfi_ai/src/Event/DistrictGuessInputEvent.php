<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Event;

use Drupal\Core\Entity\ContentEntityInterface;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Asks for the text a node translation's district is guessed from.
 *
 * Guessing is off until a module subscribes. Dispatched by the queue runner
 * (anonymous unless started with --uid) only for translations anonymous users
 * can view; leave out parts they don't see, and leave the text unset to skip.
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
