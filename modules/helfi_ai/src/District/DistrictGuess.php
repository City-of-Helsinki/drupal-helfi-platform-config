<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

/**
 * An educated guess of the Helsinki districts some content concerns.
 */
final readonly class DistrictGuess {

  /**
   * Constructs a new instance.
   *
   * @param list<\Drupal\helfi_ai\District\District> $districts
   *   The district the content is most about, as a list of at most one.
   *   Empty when the content is not about a specific place or no place could
   *   be resolved.
   * @param float|null $relevance
   *   The probability that the content concerns a specific place, or NULL
   *   when there was no text to evaluate.
   * @param list<\Drupal\helfi_ai\District\Evidence> $evidence
   *   Which mention gave which districts.
   * @param \DateTimeImmutable $generated
   *   When the guess was made.
   * @param string $version
   *   The version of the services and rules that made the guess.
   */
  public function __construct(
    public array $districts,
    public ?float $relevance,
    public array $evidence,
    public \DateTimeImmutable $generated,
    public string $version,
  ) {
  }

  /**
   * Gets the district numbers.
   *
   * @return list<int>
   *   The district numbers.
   */
  public function numbers(): array {
    return array_map(fn (District $district) => $district->number, $this->districts);
  }

  /**
   * Returns the guess as an array, suitable for JSON.
   *
   * @return array<string, mixed>
   *   The guess.
   */
  public function toArray(): array {
    return [
      'districts' => array_map(fn (District $district) => [
        'number' => $district->number,
        'name_fi' => $district->nameFi,
        'name_sv' => $district->nameSv,
      ], $this->districts),
      'relevance' => $this->relevance,
      'evidence' => array_map(fn (Evidence $evidence) => $evidence->toArray(), $this->evidence),
      'generated' => $this->generated->format(\DateTimeInterface::ATOM),
      'version' => $this->version,
    ];
  }

}
