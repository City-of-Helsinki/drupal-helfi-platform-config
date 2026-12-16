<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\helfi_ai\District\District;
use Drupal\helfi_ai\District\DistrictGuess;
use Drupal\helfi_ai\District\Districts;
use Drupal\helfi_ai\District\Evidence;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Tests the district guess value object and its parts.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuess::class)]
#[CoversClass(Evidence::class)]
#[UsesClass(District::class)]
#[UsesClass(Districts::class)]
class DistrictGuessTest extends UnitTestCase {

  /**
   * Builds a guess with every value set.
   *
   * @return \Drupal\helfi_ai\District\DistrictGuess
   *   The guess.
   */
  private function createGuess(): DistrictGuess {
    return new DistrictGuess(
      [Districts::get(11)],
      0.92,
      [
        new Evidence('Kalliossa', 'district_name', [11], NULL),
        new Evidence('Helsinginkatu 5', 'address', [11, 12], 'kartta'),
        new Evidence('Torilla', 'named_place', [], NULL),
      ],
      new \DateTimeImmutable('2026-12-15T10:30:00+02:00'),
      'v1',
    );
  }

  /**
   * A guess is converted to an array suitable for JSON.
   */
  public function testToArray(): void {
    $data = $this->createGuess()->toArray();

    $this->assertSame([
      'districts' => [['number' => 11, 'name_fi' => 'Kallio', 'name_sv' => 'Berghäll']],
      'relevance' => 0.92,
      'evidence' => [
        ['text' => 'Kalliossa', 'type' => 'district_name', 'districts' => [11], 'source' => NULL],
        ['text' => 'Helsinginkatu 5', 'type' => 'address', 'districts' => [11, 12], 'source' => 'kartta'],
        ['text' => 'Torilla', 'type' => 'named_place', 'districts' => [], 'source' => NULL],
      ],
      'generated' => '2026-12-15T10:30:00+02:00',
      'version' => 'v1',
    ], $data);
  }

  /**
   * The district numbers are reported.
   */
  public function testNumbers(): void {
    $this->assertSame([11], $this->createGuess()->numbers());

    $empty = new DistrictGuess([], NULL, [], new \DateTimeImmutable(), 'v1');
    $this->assertSame([], $empty->numbers());
  }

}
