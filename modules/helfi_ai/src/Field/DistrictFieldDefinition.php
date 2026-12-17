<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Field;

use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Builds the 'district' base field definition.
 */
final class DistrictFieldDefinition {

  /**
   * Builds a new 'district' base field definition.
   *
   * The field is computed from the district guess table, so it has no
   * storage of its own and the background guess never saves the entity. It
   * is not shown on forms or pages.
   *
   * @return array<string, \Drupal\Core\Field\BaseFieldDefinition>
   *   The field definition, keyed by field name.
   */
  public static function create(): array {
    return [
      'district' => BaseFieldDefinition::create('integer')
        ->setLabel(new TranslatableMarkup('District', [], ['context' => 'Helfi AI']))
        ->setDescription(new TranslatableMarkup(
          'The Helsinki district the content concerns, guessed in the background with AI and the city registers.',
          [],
          ['context' => 'Helfi AI'],
        ))
        ->setComputed(TRUE)
        ->setReadOnly(TRUE)
        ->setTranslatable(TRUE)
        ->setClass(DistrictItemList::class)
        ->setDisplayConfigurable('form', FALSE)
        ->setDisplayConfigurable('view', FALSE),
    ];
  }

}
