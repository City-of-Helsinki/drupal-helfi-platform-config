<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

/**
 * Which mention gave which districts, for explaining a guess.
 */
final readonly class Evidence {

  /**
   * Constructs a new instance.
   *
   * @param string $text
   *   The mention as written in the content.
   * @param string $type
   *   The mention type.
   * @param list<int> $districts
   *   The districts the mention resolved to, or an empty list.
   * @param string|null $source
   *   The register that resolved the mention, or NULL when none was used.
   */
  public function __construct(
    public string $text,
    public string $type,
    public array $districts,
    public ?string $source,
  ) {
  }

  /**
   * Returns the evidence as an array.
   *
   * @return array{text: string, type: string, districts: list<int>, source: string|null}
   *   The evidence.
   */
  public function toArray(): array {
    return [
      'text' => $this->text,
      'type' => $this->type,
      'districts' => $this->districts,
      'source' => $this->source,
    ];
  }

}
