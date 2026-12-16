<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\DatabaseExceptionWrapper;
use Drupal\Core\Database\Query\ConditionInterface;
use Drupal\Core\Database\Statement\FetchAs;

/**
 * Stores district guesses, one row per entity translation.
 *
 * The guess is kept apart from the entity, so storing it never saves the
 * entity: an editor who keeps editing is not interrupted, and neither side
 * can overwrite the other. The row also holds the processing state.
 *
 * Saving an entity marks its row pending; cron claims pending rows into the
 * queue; the queue worker stores the result only if the row still has the
 * same claim, so an edit made while guessing gets a new guess.
 */
class DistrictGuessRepository {

  /**
   * The table name.
   */
  public const string TABLE = 'helfi_ai_district_guess';

  /**
   * Base delay of the retry back-off, in seconds. Doubles on each attempt.
   */
  public const int RETRY_DELAY = 900;

  /**
   * Claimed rows older than this are claimed again, in seconds.
   */
  public const int STALE_WINDOW = 3600;

  /**
   * Started attempts before a guess fails permanently.
   */
  public const int MAX_ATTEMPTS = 5;

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
  ) {
  }

  /**
   * Gets the table schema.
   *
   * @return array<string, mixed>
   *   The schema definition.
   */
  public static function schema(): array {
    return [
      'description' => 'District guess and its processing state for one entity translation.',
      'fields' => [
        'entity_type' => [
          'type' => 'varchar_ascii',
          'length' => 32,
          'not null' => TRUE,
          'description' => 'The entity type ID.',
        ],
        'entity_id' => [
          'type' => 'varchar_ascii',
          'length' => 64,
          'not null' => TRUE,
          'description' => 'The entity ID.',
        ],
        'langcode' => [
          'type' => 'varchar_ascii',
          'length' => 12,
          'not null' => TRUE,
          'description' => 'The translation language code.',
        ],
        'state' => [
          'type' => 'varchar_ascii',
          'length' => 16,
          'not null' => TRUE,
          'default' => GuessState::Pending->value,
          'description' => 'One of pending, processing, ready or failed.',
        ],
        'attempts' => [
          'type' => 'int',
          'size' => 'tiny',
          'unsigned' => TRUE,
          'not null' => TRUE,
          'default' => 0,
          'description' => 'Attempts started since the last success.',
        ],
        'changed' => [
          'type' => 'int',
          'not null' => TRUE,
          'default' => 0,
          'description' => 'Timestamp of the last state change; also the claim.',
        ],
        'input_hash' => [
          'type' => 'varchar_ascii',
          'length' => 64,
          'not null' => FALSE,
          'description' => 'SHA-256 of the last text that was processed.',
        ],
        'failed_hash' => [
          'type' => 'varchar_ascii',
          'length' => 64,
          'not null' => FALSE,
          'description' => 'SHA-256 of the text that failed permanently.',
        ],
        'version' => [
          'type' => 'varchar_ascii',
          'length' => 128,
          'not null' => FALSE,
          'description' => 'The version of the services and rules of the guess.',
        ],
        'district' => [
          'type' => 'int',
          'size' => 'tiny',
          'unsigned' => TRUE,
          'not null' => FALSE,
          'description' => 'The guessed kaupunginosa number, or NULL.',
        ],
        'data' => [
          'type' => 'text',
          'size' => 'big',
          'not null' => FALSE,
          'description' => 'The full guess as JSON.',
        ],
        'message' => [
          'type' => 'varchar',
          'length' => 1024,
          'not null' => FALSE,
          'description' => 'The last error, never document text.',
        ],
      ],
      'primary key' => ['entity_type', 'entity_id', 'langcode'],
      'indexes' => [
        'state_changed' => ['state', 'changed'],
      ],
    ];
  }

  /**
   * Loads the record of an entity translation.
   *
   * @param string $entityType
   *   The entity type ID.
   * @param string $entityId
   *   The entity ID.
   * @param string $langcode
   *   The translation language.
   *
   * @return \Drupal\helfi_ai\District\DistrictGuessRecord|null
   *   The record, or NULL if there is none.
   */
  public function load(string $entityType, string $entityId, string $langcode): ?DistrictGuessRecord {
    try {
      $row = $this->database->select(self::TABLE, 'g')
        ->fields('g', [
          'state',
          'attempts',
          'changed',
          'input_hash',
          'failed_hash',
          'version',
          'district',
          'message',
        ])
        ->condition('entity_type', $entityType)
        ->condition('entity_id', $entityId)
        ->condition('langcode', $langcode)
        ->execute()
        ?->fetchAssoc();
    }
    catch (DatabaseExceptionWrapper) {
      // The table does not exist until the update hook has run.
      return NULL;
    }
    if (!is_array($row)) {
      return NULL;
    }

    return new DistrictGuessRecord(
      GuessState::tryFrom((string) $row['state']) ?? GuessState::Pending,
      (int) $row['attempts'],
      (int) $row['changed'],
      $row['input_hash'] ?? NULL,
      $row['failed_hash'] ?? NULL,
      $row['version'] ?? NULL,
      $row['district'] !== NULL ? (int) $row['district'] : NULL,
      $row['message'] ?? NULL,
    );
  }

  /**
   * Marks an entity translation for guessing.
   *
   * @param string $entityType
   *   The entity type ID.
   * @param string $entityId
   *   The entity ID.
   * @param string $langcode
   *   The translation language.
   * @param bool $force
   *   Guess again even if the text has not changed.
   */
  public function markPending(string $entityType, string $entityId, string $langcode, bool $force = FALSE): void {
    $now = $this->time->getCurrentTime();
    $fields = [
      'state' => GuessState::Pending->value,
      'attempts' => 0,
    ];
    if ($force) {
      $fields += ['input_hash' => NULL, 'failed_hash' => NULL];
    }

    // The changed time only moves forward, see nextChange().
    $this->database->merge(self::TABLE)
      ->insertFields($fields + ['changed' => $now])
      ->keys(['entity_type' => $entityType, 'entity_id' => $entityId, 'langcode' => $langcode])
      ->updateFields($fields)
      ->expression('changed', 'CASE WHEN changed >= :now THEN changed + 1 ELSE :now END', [':now' => $now])
      ->execute();
  }

  /**
   * Claims rows for guessing.
   *
   * Claims pending rows whose retry back-off has elapsed, and rows that were
   * claimed but did not finish within the stale window, e.g. because the
   * runner crashed or the queue item was lost. A row that did not finish
   * after its last allowed attempt fails instead, so a row that always
   * crashes the runner is not retried forever.
   *
   * @param int $limit
   *   The maximum number of rows to claim.
   *
   * @return list<\Drupal\helfi_ai\District\DistrictGuessItem>
   *   The claimed rows.
   */
  public function claim(int $limit): array {
    $now = $this->time->getCurrentTime();

    $claimable = $this->database->condition('OR')
      ->condition($this->database->condition('AND')
        ->condition('state', GuessState::Pending->value)
        ->condition($this->database->condition('OR')
          ->condition('attempts', 0)
          ->where('changed <= :now - :delay * POW(2, attempts) / 2', [
            ':now' => $now,
            ':delay' => self::RETRY_DELAY,
          ])))
      ->condition($this->database->condition('AND')
        ->condition('state', GuessState::Processing->value)
        ->condition('changed', $now - self::STALE_WINDOW, '<'));

    $rows = $this->database->select(self::TABLE, 'g')
      ->fields('g', ['entity_type', 'entity_id', 'langcode', 'state', 'attempts', 'changed'])
      ->condition($claimable)
      ->orderBy('changed')
      ->range(0, $limit)
      ->execute()
      ?->fetchAll(FetchAs::Associative) ?: [];

    $items = [];
    foreach ($rows as $row) {
      $claim = max($now, (int) $row['changed'] + 1);
      $item = new DistrictGuessItem((string) $row['entity_type'], (string) $row['entity_id'], (string) $row['langcode'], $claim);
      $stale = $row['state'] === GuessState::Processing->value;
      $failed = $stale && (int) $row['attempts'] >= self::MAX_ATTEMPTS;

      // One row at a time, and only if it has not changed since it was
      // selected: a save or another claim in between wins.
      $updated = $this->database->update(self::TABLE)
        ->fields([
          'state' => $failed ? GuessState::Failed->value : GuessState::Processing->value,
          'changed' => $claim,
        ] + ($stale ? ['message' => 'The guess did not finish.'] : []))
        ->condition($this->keyCondition($item))
        ->condition('state', $row['state'])
        ->condition('changed', $row['changed'])
        ->execute();

      if ($updated && !$failed) {
        $items[] = $item;
      }
    }
    return $items;
  }

  /**
   * Starts processing a claimed row.
   *
   * Counts the attempt and renews the claim, so a row that waited in the
   * queue is not taken as unfinished while it is being guessed.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The claimed item.
   *
   * @return \Drupal\helfi_ai\District\DistrictGuessItem|null
   *   The item with the renewed claim, or NULL when the row was marked
   *   pending again, deleted or claimed anew.
   */
  public function begin(DistrictGuessItem $item): ?DistrictGuessItem {
    $claim = $this->nextChange($item);
    $updated = $this->database->update(self::TABLE)
      ->fields(['changed' => $claim])
      ->expression('attempts', 'attempts + 1')
      ->condition($this->claimed($item))
      ->execute();

    return $updated ? new DistrictGuessItem($item->entityType, $item->entityId, $item->langcode, $claim) : NULL;
  }

  /**
   * Puts a started row back to pending without counting the attempt.
   *
   * For errors that are not caused by the row, such as an invalid API key.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The item returned by begin().
   *
   * @return bool
   *   FALSE when the claim is no longer current.
   */
  public function release(DistrictGuessItem $item): bool {
    $updated = $this->database->update(self::TABLE)
      ->fields([
        'state' => GuessState::Pending->value,
        'changed' => $this->nextChange($item),
      ])
      ->expression('attempts', 'CASE WHEN attempts > 0 THEN attempts - 1 ELSE 0 END')
      ->condition($this->claimed($item))
      ->execute();

    return $updated > 0;
  }

  /**
   * Deletes a claimed row, as its entity translation no longer exists.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The claimed item.
   *
   * @return bool
   *   FALSE when the claim is no longer current and nothing was deleted.
   */
  public function deleteClaimed(DistrictGuessItem $item): bool {
    $deleted = $this->database->delete(self::TABLE)
      ->condition($this->claimed($item))
      ->execute();

    return $deleted > 0;
  }

  /**
   * Marks a claimed row ready without a new guess, as its text has not changed.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The claimed item.
   *
   * @return bool
   *   FALSE when the claim is no longer current.
   */
  public function markReady(DistrictGuessItem $item): bool {
    return $this->updateClaimed($item, [
      'state' => GuessState::Ready->value,
      'attempts' => 0,
      'message' => NULL,
    ]);
  }

  /**
   * Clears the guess of a claimed row whose translation is not guessed.
   *
   * The row is kept, so saving the entity again without changes does not
   * mark it again. It has the current version, so recomputing outdated
   * guesses skips it.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The claimed item.
   *
   * @return bool
   *   FALSE when the claim is no longer current.
   */
  public function markSkipped(DistrictGuessItem $item): bool {
    return $this->updateClaimed($item, [
      'state' => GuessState::Ready->value,
      'attempts' => 0,
      'input_hash' => NULL,
      'failed_hash' => NULL,
      'version' => DistrictGuesser::VERSION,
      'district' => NULL,
      'data' => NULL,
      'message' => NULL,
    ]);
  }

  /**
   * Stores a guess for a claimed row.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The claimed item.
   * @param \Drupal\helfi_ai\District\DistrictGuess $guess
   *   The guess.
   * @param string $inputHash
   *   Hash of the text the guess was made from.
   *
   * @return bool
   *   FALSE when the claim is no longer current and nothing was stored.
   */
  public function complete(DistrictGuessItem $item, DistrictGuess $guess, string $inputHash): bool {
    return $this->updateClaimed($item, [
      'state' => GuessState::Ready->value,
      'attempts' => 0,
      'input_hash' => $inputHash,
      'failed_hash' => NULL,
      'version' => $guess->version,
      'district' => $guess->numbers()[0] ?? NULL,
      'data' => json_encode($guess->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
      'message' => NULL,
    ]);
  }

  /**
   * Puts a claimed row back for a later retry after a failed attempt.
   *
   * The attempt was counted when it began.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The claimed item.
   * @param string $message
   *   The error message.
   *
   * @return bool
   *   FALSE when the claim is no longer current.
   */
  public function recordFailure(DistrictGuessItem $item, string $message): bool {
    return $this->updateClaimed($item, [
      'state' => GuessState::Pending->value,
      'message' => mb_substr($message, 0, 1024),
    ]);
  }

  /**
   * Marks a claimed row failed for its current text.
   *
   * The previous guess is kept. Changing the text, or forcing, retries.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The claimed item.
   * @param string|null $inputHash
   *   Hash of the text that failed, or NULL if it was not read.
   * @param string $message
   *   The error message.
   *
   * @return bool
   *   FALSE when the claim is no longer current.
   */
  public function markFailed(DistrictGuessItem $item, ?string $inputHash, string $message): bool {
    return $this->updateClaimed($item, [
      'state' => GuessState::Failed->value,
      'failed_hash' => $inputHash,
      'message' => mb_substr($message, 0, 1024),
    ]);
  }

  /**
   * Deletes the guess of an entity translation.
   *
   * @param string $entityType
   *   The entity type ID.
   * @param string $entityId
   *   The entity ID.
   * @param string $langcode
   *   The translation language.
   */
  public function deleteTranslation(string $entityType, string $entityId, string $langcode): void {
    $this->database->delete(self::TABLE)
      ->condition('entity_type', $entityType)
      ->condition('entity_id', $entityId)
      ->condition('langcode', $langcode)
      ->execute();
  }

  /**
   * Deletes the guesses of all translations of an entity.
   *
   * @param string $entityType
   *   The entity type ID.
   * @param string $entityId
   *   The entity ID.
   */
  public function deleteEntity(string $entityType, string $entityId): void {
    $this->database->delete(self::TABLE)
      ->condition('entity_type', $entityType)
      ->condition('entity_id', $entityId)
      ->execute();
  }

  /**
   * Finds rows by state.
   *
   * @param \Drupal\helfi_ai\District\GuessState $state
   *   The state.
   * @param string|null $notVersion
   *   Only rows whose version differs from this.
   * @param string|null $langcode
   *   Only rows of this language.
   * @param int|null $limit
   *   The maximum number of rows.
   *
   * @return list<array{entity_type: string, entity_id: string, langcode: string}>
   *   The row keys.
   */
  public function findKeys(GuessState $state, ?string $notVersion = NULL, ?string $langcode = NULL, ?int $limit = NULL): array {
    $query = $this->database->select(self::TABLE, 'g')
      ->fields('g', ['entity_type', 'entity_id', 'langcode'])
      ->condition('state', $state->value)
      ->orderBy('entity_type')
      ->orderBy('entity_id')
      ->orderBy('langcode');
    if ($notVersion !== NULL) {
      $query->condition($this->database->condition('OR')
        ->condition('version', $notVersion, '<>')
        ->isNull('version'));
    }
    if ($langcode !== NULL) {
      $query->condition('langcode', $langcode);
    }
    if ($limit !== NULL) {
      $query->range(0, $limit);
    }
    $keys = [];
    foreach ($query->execute()?->fetchAll(FetchAs::Associative) ?: [] as $row) {
      $keys[] = [
        'entity_type' => (string) $row['entity_type'],
        'entity_id' => (string) $row['entity_id'],
        'langcode' => (string) $row['langcode'],
      ];
    }
    return $keys;
  }

  /**
   * Updates a row only if its claim is still current.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The claimed item.
   * @param array<string, mixed> $fields
   *   The fields to set.
   *
   * @return bool
   *   TRUE when the row was updated.
   */
  private function updateClaimed(DistrictGuessItem $item, array $fields): bool {
    $updated = $this->database->update(self::TABLE)
      ->fields($fields + ['changed' => $this->nextChange($item)])
      ->condition($this->claimed($item))
      ->execute();

    return $updated > 0;
  }

  /**
   * Gets the change time for a write made under a claim.
   *
   * The change time is also the claim, so it never moves backwards: an old
   * claim must never match again, even when several changes happen within
   * the same second.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The claimed item.
   *
   * @return int
   *   The change time.
   */
  private function nextChange(DistrictGuessItem $item): int {
    return max($this->time->getCurrentTime(), $item->claim + 1);
  }

  /**
   * Builds the condition that matches a row only while its claim is current.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The claimed item.
   *
   * @return \Drupal\Core\Database\Query\ConditionInterface
   *   The condition.
   */
  private function claimed(DistrictGuessItem $item): ConditionInterface {
    return $this->keyCondition($item)
      ->condition('state', GuessState::Processing->value)
      ->condition('changed', $item->claim);
  }

  /**
   * Builds the primary key condition of an item.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessItem $item
   *   The item.
   *
   * @return \Drupal\Core\Database\Query\ConditionInterface
   *   The condition.
   */
  private function keyCondition(DistrictGuessItem $item): ConditionInterface {
    return $this->database->condition('AND')
      ->condition('entity_type', $item->entityType)
      ->condition('entity_id', $item->entityId)
      ->condition('langcode', $item->langcode);
  }

}
