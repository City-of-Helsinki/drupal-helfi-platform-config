<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Recommendations;

use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Sql\DefaultTableMapping;
use Drupal\Core\Entity\Sql\SqlEntityStorageInterface;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Copies the settings from the helfi_recommendations field.
 *
 * @todo Remove together with the helfi_recommendations module.
 */
final readonly class LegacySettingsMigrator {

  /**
   * The helfi_recommendations field.
   */
  public const string LEGACY_FIELD_NAME = 'field_recommended_topics';

  /**
   * Number of entities copied in one batch.
   */
  private const int BATCH_SIZE = 500;

  public function __construct(
    private Connection $database,
    private EntityTypeManagerInterface $entityTypeManager,
    private EntityFieldManagerInterface $entityFieldManager,
    private RecommendationSettings $settings,
  ) {
  }

  /**
   * Copies the settings in batches.
   *
   * @param array<string, mixed> $sandbox
   *   The batch sandbox.
   * @param \Drupal\helfi_search\Recommendations\DTO\RecommendationSettingsBundle[]|null $bundles
   *   The bundles to copy. Defaults to all bundles that opted in.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   A message when the migration is finished.
   */
  public function migrate(array &$sandbox, ?array $bundles = NULL): ?TranslatableMarkup {
    if (!isset($sandbox['entity_types'])) {
      $sandbox['entity_types'] = $this->getMigratableBundles($bundles ?? $this->settings->getBundles());
      $sandbox['last_id'] = NULL;
      $sandbox['copied'] = 0;
    }

    $entityTypeId = array_key_first($sandbox['entity_types']);

    if ($entityTypeId !== NULL) {
      $ids = $this->copyBatch($entityTypeId, $sandbox['entity_types'][$entityTypeId], $sandbox['last_id']);
      $sandbox['copied'] += count($ids);

      if (count($ids) < self::BATCH_SIZE) {
        $this->entityTypeManager->getStorage($entityTypeId)->resetCache();
        unset($sandbox['entity_types'][$entityTypeId]);
        $sandbox['last_id'] = NULL;
      }
      else {
        $sandbox['last_id'] = end($ids);
      }
    }

    $sandbox['#finished'] = $sandbox['entity_types'] ? 0.5 : 1;

    if ($sandbox['#finished'] < 1) {
      return NULL;
    }

    return new TranslatableMarkup('Copied recommendation settings of @count entities.', [
      '@count' => $sandbox['copied'],
    ]);
  }

  /**
   * Gets the bundles that have both fields installed.
   *
   * @param \Drupal\helfi_search\Recommendations\DTO\RecommendationSettingsBundle[] $bundles
   *   The bundles.
   *
   * @return array<string, string[]>
   *   Bundles, keyed by entity type.
   */
  private function getMigratableBundles(array $bundles): array {
    $migratable = [];

    foreach ($bundles as $bundle) {
      if (!$this->entityTypeManager->hasDefinition($bundle->entityType)) {
        continue;
      }

      $definitions = $this->entityFieldManager->getFieldStorageDefinitions($bundle->entityType);

      if (!isset($definitions[self::LEGACY_FIELD_NAME], $definitions[RecommendationSettings::FIELD_NAME])) {
        continue;
      }

      $tables = $this->getTables($bundle->entityType);
      if (!$this->database->schema()->tableExists($tables['source']) || !$this->database->schema()->tableExists($tables['target'])) {
        continue;
      }

      $migratable[$bundle->entityType][] = $bundle->bundle;
    }

    return $migratable;
  }

  /**
   * Copies a batch of entities.
   *
   * @param string $entityTypeId
   *   The entity type.
   * @param string[] $bundles
   *   The bundles.
   * @param int|string|null $lastId
   *   The last entity ID of the previous batch.
   *
   * @return list<int|string>
   *   The copied entity IDs.
   */
  private function copyBatch(string $entityTypeId, array $bundles, int|string|null $lastId): array {
    $tables = $this->getTables($entityTypeId);
    $source = $tables['sourceColumns'];
    $target = $tables['targetColumns'];

    $query = $this->database->select($tables['source'], 's')
      ->fields('s', ['entity_id'])
      ->condition('bundle', $bundles, 'IN')
      ->condition('deleted', 0)
      ->orderBy('entity_id')
      ->range(0, self::BATCH_SIZE)
      ->distinct();

    if ($lastId !== NULL) {
      $query->condition('entity_id', $lastId, '>');
    }

    $ids = $query->execute()->fetchCol();

    if (!$ids) {
      return [];
    }

    $query = $this->database->select($tables['source'], 's')
      ->fields('s')
      ->condition('s.entity_id', $ids, 'IN')
      ->condition('s.deleted', 0);

    // The legacy field stores 'Show this page in recommendations for other
    // pages' as the status of the referenced suggested topics entity.
    if ($this->database->schema()->tableExists('suggested_topics')) {
      $query->leftJoin('suggested_topics', 'st', sprintf('[st].[uuid] = [s].[%s]', $source['target_id']));
      $query->addField('st', 'status', 'legacy_status');
    }

    $rows = $query->execute()->fetchAll(FetchAs::Associative);

    $transaction = $this->database->startTransaction();

    try {
      // Copying the same entities again replaces the earlier copy.
      $this->database->delete($tables['target'])
        ->condition('entity_id', $ids, 'IN')
        ->execute();

      $insert = $this->database->insert($tables['target'])->fields([
        'bundle',
        'deleted',
        'entity_id',
        'revision_id',
        'langcode',
        'delta',
        $target['show_in_recommendations'],
        $target['show_block'],
        $target['instances'],
        $target['content_types'],
      ]);

      foreach ($rows as $row) {
        $insert->values([
          $row['bundle'],
          $row['deleted'],
          $row['entity_id'],
          $row['revision_id'],
          $row['langcode'],
          $row['delta'],
          $row['legacy_status'] ?? NULL,
          $row[$source['show_block']] ?? NULL,
          serialize(self::toList($row[$source['instances']] ?? NULL)),
          serialize(self::toContentTypes($row[$source['content_types']] ?? NULL)),
        ]);
      }

      $insert->execute();
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }

    $transaction->commitOrRelease();

    return array_values($ids);
  }

  /**
   * Converts serialized checkbox values to a list of the checked options.
   *
   * @return string[]
   *   The checked options.
   */
  private static function toList(?string $serialized): array {
    $values = $serialized ? unserialize($serialized, ['allowed_classes' => FALSE]) : [];

    if (!is_array($values)) {
      return [];
    }

    // Unchecked options are stored as 0.
    return array_values(array_filter($values, static fn (mixed $value): bool => is_string($value) && $value !== ''));
  }

  /**
   * Converts the legacy content type options to bundles keyed by entity type.
   *
   * @return array<string, string[]>
   *   The checked bundles, keyed by entity type.
   */
  private static function toContentTypes(?string $serialized): array {
    $contentTypes = [];

    // The legacy options are 'entity_type|bundle' strings.
    foreach (self::toList($serialized) as $option) {
      $parts = explode('|', $option);

      if (count($parts) === 2) {
        [$entityType, $bundle] = $parts;
        $contentTypes[$entityType][] = $bundle;
      }
    }

    return $contentTypes;
  }

  /**
   * Gets the table and column names of the fields.
   *
   * @return array{source: string, target: string, sourceColumns: array<string, string>, targetColumns: array<string, string>}
   *   The names.
   */
  private function getTables(string $entityTypeId): array {
    $storage = $this->entityTypeManager->getStorage($entityTypeId);
    assert($storage instanceof SqlEntityStorageInterface);

    $mapping = $storage->getTableMapping();
    assert($mapping instanceof DefaultTableMapping);
    $definitions = $this->entityFieldManager->getFieldStorageDefinitions($entityTypeId);
    $source = $definitions[self::LEGACY_FIELD_NAME];
    $target = $definitions[RecommendationSettings::FIELD_NAME];
    assert($source instanceof FieldStorageDefinitionInterface && $target instanceof FieldStorageDefinitionInterface);

    return [
      'source' => $mapping->getDedicatedDataTableName($source),
      'target' => $mapping->getDedicatedDataTableName($target),
      'sourceColumns' => $mapping->getColumnNames(self::LEGACY_FIELD_NAME),
      'targetColumns' => $mapping->getColumnNames(RecommendationSettings::FIELD_NAME),
    ];
  }

}
