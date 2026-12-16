<?php

declare(strict_types=1);

namespace Drupal\helfi_ai_district_test\EventSubscriber;

use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\State\StateInterface;
use Drupal\helfi_ai\Event\DistrictGuessInputEvent;
use Drupal\node\NodeInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Guesses published nodes from their title.
 *
 * State keys change the behaviour in tests:
 * - helfi_ai_district_test.throw: throw an exception.
 * - helfi_ai_district_test.unpublished: set the text of unpublished nodes too.
 * - helfi_ai_district_test.account: the ID of the last current user.
 */
final class DistrictGuessInputSubscriber implements EventSubscriberInterface {

  public function __construct(
    private readonly StateInterface $state,
    private readonly AccountProxyInterface $currentUser,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [DistrictGuessInputEvent::class => 'onInput'];
  }

  /**
   * Sets the node title as the text.
   */
  public function onInput(DistrictGuessInputEvent $event): void {
    $this->state->set('helfi_ai_district_test.account', (int) $this->currentUser->id());

    if ($this->state->get('helfi_ai_district_test.throw')) {
      throw new \RuntimeException('Test subscriber failure');
    }
    $node = $event->entity;
    if ($node instanceof NodeInterface && ($node->isPublished() || $this->state->get('helfi_ai_district_test.unpublished'))) {
      $event->setText((string) $node->label());
    }
  }

}
