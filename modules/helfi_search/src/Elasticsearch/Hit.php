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

  /**
   * Reads a date field as a timestamp.
   *
   * @param string $field
   *   The field name.
   *
   * @return int|null
   *   The timestamp, or NULL if the field is missing or not a date.
   */
  public function timestamp(string $field): ?int {
    return self::toTimestamp($this->source[$field] ?? NULL);
  }

  /**
   * Converts a date value to a timestamp.
   *
   * @param mixed $value
   *   A timestamp, a date string or a list whose first item is either.
   *
   * @return int|null
   *   The timestamp, or NULL if the value is not a date.
   */
  public static function toTimestamp(mixed $value): ?int {
    if (is_array($value)) {
      $value = array_first($value);
    }

    if (is_numeric($value)) {
      return (int) $value;
    }

    if (is_string($value) && ($time = strtotime($value)) !== FALSE) {
      return $time;
    }

    return NULL;
  }

  /**
   * Reads a property of every item of a nested field as a string.
   *
   * @param string $field
   *   The nested field name.
   * @param string $property
   *   The property of the nested items.
   *
   * @return list<string>
   *   The values by item position. Missing values are empty strings.
   */
  public function nestedStrings(string $field, string $property): array {
    $items = is_array($this->source[$field] ?? NULL) ? $this->source[$field] : [];

    $values = [];
    foreach ($items as $item) {
      $value = is_array($item) ? ($item[$property] ?? NULL) : NULL;
      $values[] = is_string($value) ? $value : '';
    }

    return $values;
  }

  /**
   * Gets the position of the first nested item of named inner hits.
   *
   * @param string $name
   *   The inner hits name.
   *
   * @return int|null
   *   The nested offset, or NULL if the inner hits are empty.
   */
  public function innerHitOffset(string $name): ?int {
    $offset = $this->hit['inner_hits'][$name]['hits']['hits'][0]['_nested']['offset'] ?? NULL;

    return is_int($offset) ? $offset : NULL;
  }

}
