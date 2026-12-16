<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

/**
 * An entity translation claimed for guessing, as a queue item.
 */
final readonly class DistrictGuessItem {

  /**
   * Constructs a new instance.
   *
   * @param string $entityType
   *   The entity type ID.
   * @param string $entityId
   *   The entity ID.
   * @param string $langcode
   *   The translation language.
   * @param int $claim
   *   The claim time. The result is stored only if the row still has it, so
   *   an edit made while guessing is not overwritten by an outdated result.
   */
  public function __construct(
    public string $entityType,
    public string $entityId,
    public string $langcode,
    public int $claim,
  ) {
  }

}
