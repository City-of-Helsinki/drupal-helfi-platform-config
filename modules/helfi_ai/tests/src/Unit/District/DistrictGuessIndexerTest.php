<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\helfi_ai\District\DistrictGuessIndexer;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Item\FieldInterface;
use Drupal\search_api\Plugin\search_api\datasource\ContentEntityTrackingManager;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\MockObject\MockObject;

/**
 * Tests refreshing caches and search indexes after a guess changes.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuessIndexer::class)]
class DistrictGuessIndexerTest extends UnitTestCase {

  /**
   * The entity translation.
   */
  private ContentEntityInterface&MockObject $translation;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('sv');
    $this->translation = $this->createMock(ContentEntityInterface::class);
    $this->translation->method('getEntityTypeId')->willReturn('node');
    $this->translation->method('id')->willReturn(12);
    $this->translation->method('language')->willReturn($language);
  }

  /**
   * Creates an entity type manager whose node cache must be reset once.
   *
   * @return \Drupal\Core\Entity\EntityTypeManagerInterface
   *   The entity type manager.
   */
  private function createEntityTypeManager(): EntityTypeManagerInterface {
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->expects($this->once())->method('resetCache')->with(['12']);
    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->with('node')->willReturn($storage);
    return $entityTypeManager;
  }

  /**
   * Creates an index mock with fields of the given property paths.
   *
   * @param string[] $propertyPaths
   *   The property paths of the node datasource fields.
   * @param bool $tracked
   *   Whether the index should get the item tracked as updated.
   *
   * @return \Drupal\search_api\IndexInterface&\PHPUnit\Framework\MockObject\MockObject
   *   The index.
   */
  private function createIndex(array $propertyPaths, bool $tracked): IndexInterface&MockObject {
    $fields = [];
    foreach ($propertyPaths as $i => $path) {
      $field = $this->createMock(FieldInterface::class);
      $field->method('getPropertyPath')->willReturn($path);
      $fields["field_$i"] = $field;
    }
    $index = $this->createMock(IndexInterface::class);
    $index->method('getFieldsByDatasource')->with('entity:node')->willReturn($fields);
    $index->expects($tracked ? $this->once() : $this->never())
      ->method('trackItemsUpdated')
      ->with('entity:node', ['12:sv']);
    return $index;
  }

  /**
   * Tests refreshing without Search API.
   */
  public function testRefreshWithoutSearchApi(): void {
    (new DistrictGuessIndexer($this->createEntityTypeManager()))->refresh($this->translation);
  }

  /**
   * Tests that only indexes with a district field are updated.
   */
  public function testRefreshIndexes(): void {
    $trackingManager = $this->createMock(ContentEntityTrackingManager::class);
    $trackingManager->expects($this->once())
      ->method('getIndexesForEntity')
      ->with($this->translation)
      ->willReturn([
        // Two district fields: tracked once.
        $this->createIndex(['title', 'district', 'district'], TRUE),
        $this->createIndex(['title', 'district:name', 'districts'], FALSE),
        $this->createIndex([], FALSE),
      ]);

    (new DistrictGuessIndexer($this->createEntityTypeManager(), $trackingManager))->refresh($this->translation);
  }

  /**
   * Tests refreshing an entity in no index.
   */
  public function testRefreshNoIndexes(): void {
    $trackingManager = $this->createMock(ContentEntityTrackingManager::class);
    $trackingManager->expects($this->once())->method('getIndexesForEntity')->willReturn([]);

    (new DistrictGuessIndexer($this->createEntityTypeManager(), $trackingManager))->refresh($this->translation);
  }

}
