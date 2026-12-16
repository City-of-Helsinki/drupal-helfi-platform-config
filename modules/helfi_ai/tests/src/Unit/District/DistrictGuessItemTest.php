<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\helfi_ai\District\DistrictGuessItem;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the district guess queue item.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuessItem::class)]
class DistrictGuessItemTest extends UnitTestCase {

  /**
   * An item survives the serialization of the database queue.
   */
  public function testSerialization(): void {
    $item = new DistrictGuessItem('node', '12', 'sv', 1765800000);

    $restored = unserialize(serialize($item), ['allowed_classes' => [DistrictGuessItem::class]]);

    $this->assertInstanceOf(DistrictGuessItem::class, $restored);
    $this->assertEquals($item, $restored);
    $this->assertSame('node', $restored->entityType);
    $this->assertSame('12', $restored->entityId);
    $this->assertSame('sv', $restored->langcode);
    $this->assertSame(1765800000, $restored->claim);
  }

}
