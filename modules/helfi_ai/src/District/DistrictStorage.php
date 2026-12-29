<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

use Drupal\Core\Database\Connection;

/**
 * Stores the guessed district of each entity translation.
 */
class DistrictStorage {

  public const string TABLE = 'helfi_ai_district';

  public function __construct(
    private readonly Connection $connection,
  ) {}

  /**
   * Loads the row of a translation.
   *
   * @param string $entityType
   *   The entity type ID.
   * @param string $id
   *   The entity ID.
   * @param string $langcode
   *   The language code.
   *
   * @return array{district: int|null, hash: string}|null
   *   The row, or NULL if there is none.
   */
  public function get(string $entityType, string $id, string $langcode): ?array {
    $row = $this->connection->select(self::TABLE, 'd')
      ->fields('d', ['district', 'hash'])
      ->condition('entity_type', $entityType)
      ->condition('entity_id', $id)
      ->condition('langcode', $langcode)
      ->execute()
      ?->fetchAssoc();

    if (!$row) {
      return NULL;
    }
    return [
      'district' => $row['district'] === NULL ? NULL : (int) $row['district'],
      'hash' => (string) $row['hash'],
    ];
  }

  /**
   * Stores the district of a translation.
   *
   * @param string $entityType
   *   The entity type ID.
   * @param string $id
   *   The entity ID.
   * @param string $langcode
   *   The language code.
   * @param int|null $district
   *   The district number, or NULL for none.
   * @param string $hash
   *   Hash of the text and DistrictGuesser::VERSION.
   */
  public function set(string $entityType, string $id, string $langcode, ?int $district, string $hash): void {
    $this->connection->merge(self::TABLE)
      ->keys(['entity_type' => $entityType, 'entity_id' => $id, 'langcode' => $langcode])
      ->fields(['district' => $district, 'hash' => $hash])
      ->execute();
  }

  /**
   * Deletes the rows of an entity, or of one translation.
   *
   * @param string $entityType
   *   The entity type ID.
   * @param string $id
   *   The entity ID.
   * @param string|null $langcode
   *   The language code, or NULL for all translations.
   */
  public function delete(string $entityType, string $id, ?string $langcode = NULL): void {
    $query = $this->connection->delete(self::TABLE)
      ->condition('entity_type', $entityType)
      ->condition('entity_id', $id);

    if ($langcode !== NULL) {
      $query->condition('langcode', $langcode);
    }
    $query->execute();
  }

}
