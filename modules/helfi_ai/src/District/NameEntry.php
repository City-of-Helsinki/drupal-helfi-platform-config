<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

/**
 * The districts of a name in the city's name register.
 */
final readonly class NameEntry {

  /**
   * Constructs a new instance.
   *
   * @param list<int> $districts
   *   The districts the name lies in.
   * @param bool $specific
   *   Whether the name is an area (kaupunginosa, osa-alue, …) rather than,
   *   for example, a street that may cross several districts.
   */
  public function __construct(
    public array $districts,
    public bool $specific,
  ) {
  }

}
