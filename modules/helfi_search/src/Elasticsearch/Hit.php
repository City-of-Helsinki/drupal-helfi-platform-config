<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Elasticsearch;

/**
 * Reads values from an Elasticsearch hit of a Search API index.
 */
final readonly class Hit {

  /**
   * The indexed fields.
   *
   * @var array<string, mixed>
   */
  private array $source;

  /**
   * Constructs a new instance.
   *
   * @param array<string, mixed> $hit
   *   The hit.
   */
  public function __construct(private array $hit) {
    $this->source = is_array($hit['_source'] ?? NULL) ? $hit['_source'] : [];
  }

  /**
   * The document ID, or an empty string if the hit has none.
   */
  public function id(): string {
    return is_string($this->hit['_id'] ?? NULL) ? $this->hit['_id'] : '';
  }

  /**
   * The relevance score, or 0 if the hit has none.
   */
  public function score(): float {
    return is_numeric($this->hit['_score'] ?? NULL) ? (float) $this->hit['_score'] : 0.0;
  }

  /**
   * Reads a field as a string.
   *
   * @param string $field
   *   The field name.
   *
   * @return string
   *   The value, or an empty string if the field is missing or not scalar.
   */
  public function string(string $field): string {
    $value = $this->source[$field] ?? NULL;

    if (is_array($value)) {
      $value = array_first($value);
    }

    return is_scalar($value) ? (string) $value : '';
  }

}
