<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Queue\QueueFactory;
use Drupal\helfi_ai\District\DistrictStorage;
use Drupal\helfi_ai\Event\DistrictGuessInputEvent;
use Drupal\helfi_ai\Plugin\QueueWorker\DistrictGuessQueueWorker;
use Drupal\node\NodeInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

/**
 * Hook implementations for district guesses.
 */
class DistrictGuessHooks {

  use AutowireTrait;

  public function __construct(
    private readonly QueueFactory $queueFactory,
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly DistrictStorage $storage,
  ) {
  }

  /**
   * Implements hook_entity_field_access().
   *
   * The guessed district is not exposed on forms, JSON:API or Views.
   */
  #[Hook('entity_field_access')]
  public function entityFieldAccess(string $operation, FieldDefinitionInterface $field_definition): AccessResultInterface {
    if ($field_definition->getTargetEntityTypeId() === 'node' && $field_definition->getName() === 'district') {
      return AccessResult::forbidden('The district is not exposed.');
    }
    return AccessResult::neutral();
  }

  /**
   * Implements hook_ENTITY_TYPE_insert() and hook_ENTITY_TYPE_update() for nodes.
   */
  #[Hook('node_insert')]
  #[Hook('node_update')]
  public function nodeSave(NodeInterface $node): void {
    // Guessing is off until an instance subscribes to the input event.
    if (!$this->eventDispatcher->hasListeners(DistrictGuessInputEvent::class)) {
      return;
    }
    // Unchanged translations are skipped by the worker by their text hash.
    $queue = $this->queueFactory->get(DistrictGuessQueueWorker::ID);
    foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
      $queue->createItem(['entity_type' => 'node', 'entity_id' => (string) $node->id(), 'langcode' => $langcode]);
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for node entities.
   */
  #[Hook('node_delete')]
  public function nodeDelete(NodeInterface $node): void {
    $this->storage->delete('node', (string) $node->id());
  }

  /**
   * Implements hook_ENTITY_TYPE_translation_delete() for node entities.
   */
  #[Hook('node_translation_delete')]
  public function nodeTranslationDelete(NodeInterface $translation): void {
    $this->storage->delete('node', (string) $translation->id(), $translation->language()->getId());
  }

}
