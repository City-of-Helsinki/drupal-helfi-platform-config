<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

/**
 * A Helsinki kaupunginosa (city district).
 */
final readonly class District {

  /**
   * Constructs a new instance.
   *
   * @param int $number
   *   The official district number, 1–59.
   * @param string $nameFi
   *   The Finnish name.
   * @param string $nameSv
   *   The Swedish name.
   */
  public function __construct(
    public int $number,
    public string $nameFi,
    public string $nameSv,
  ) {
  }

}
