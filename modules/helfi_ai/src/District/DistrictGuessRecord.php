<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

/**
 * The stored district guess of one entity translation.
 */
final readonly class DistrictGuessRecord {

  /**
   * Constructs a new instance.
   *
   * @param \Drupal\helfi_ai\District\GuessState $state
   *   The processing state.
   * @param int $attempts
   *   Attempts started since the last success.
   * @param int $changed
   *   When the state last changed.
   * @param string|null $inputHash
   *   Hash of the last text that was processed.
   * @param string|null $failedHash
   *   Hash of the text that failed permanently.
   * @param string|null $version
   *   DistrictGuesser::VERSION of the stored guess.
   * @param int|null $district
   *   The guessed district of the last completed guess, or NULL.
   * @param string|null $message
   *   The last error, or NULL.
   */
  public function __construct(
    public GuessState $state,
    public int $attempts,
    public int $changed,
    public ?string $inputHash,
    public ?string $failedHash,
    public ?string $version,
    public ?int $district,
    public ?string $message = NULL,
  ) {
  }

}
