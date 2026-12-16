<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

/**
 * The districts resolved from place mentions.
 */
final readonly class ResolvedDistricts {

  /**
   * Constructs a new instance.
   *
   * @param list<int> $districts
   *   The winning district, or an empty list. A list keeps the data shape
   *   open, but the resolver returns at most one district.
   * @param list<\Drupal\helfi_ai\District\Evidence> $evidence
   *   The evidence for each subject mention.
   */
  public function __construct(
    public array $districts,
    public array $evidence,
  ) {
  }

}
