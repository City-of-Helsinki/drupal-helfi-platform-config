<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\helfi_ai\District\DistrictInput;
use Drupal\helfi_ai\District\DistrictStorage;
use Drupal\node\NodeInterface;

/**
 * Hook implementations for district guesses.
 */
class DistrictGuessHooks {

  use AutowireTrait;

  public function __construct(
    private readonly DistrictInput $input,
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
    $this->input->queue($node);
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
