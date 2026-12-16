<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\helfi_ai\District\District;
use Drupal\helfi_ai\District\Districts;
use Drupal\helfi_ai\District\NameRegister;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\Attributes\UsesMethod;

/**
 * Tests the Helsinki district table.
 */
#[Group('helfi_ai')]
#[CoversClass(Districts::class)]
#[UsesClass(District::class)]
#[UsesMethod(NameRegister::class, 'normalizeName')]
class DistrictsTest extends UnitTestCase {

  /**
   * The table has districts 1–59, each with a Finnish and a Swedish name.
   */
  public function testNames(): void {
    $this->assertSame(range(1, 59), array_keys(Districts::NAMES));

    foreach (Districts::NAMES as $number => $names) {
      $this->assertCount(2, $names, "District $number");
      $this->assertNotSame('', trim($names[0]), "District $number Finnish name");
      $this->assertNotSame('', trim($names[1]), "District $number Swedish name");
    }
  }

  /**
   * Only 1–59 are district numbers.
   */
  #[TestWith([1, TRUE])]
  #[TestWith([59, TRUE])]
  #[TestWith([0, FALSE])]
  #[TestWith([60, FALSE])]
  #[TestWith([-1, FALSE])]
  public function testIsValid(int $number, bool $expected): void {
    $this->assertSame($expected, Districts::isValid($number));
  }

  /**
   * A district is built from the table.
   */
  public function testGet(): void {
    $district = Districts::get(47);

    $this->assertSame(47, $district->number);
    $this->assertSame('Mellunkylä', $district->nameFi);
    $this->assertSame('Mellungsby', $district->nameSv);
  }

  /**
   * An unknown district number throws.
   */
  #[TestWith([0])]
  #[TestWith([60])]
  public function testGetInvalid(int $number): void {
    $this->expectException(\OutOfRangeException::class);
    $this->expectExceptionMessage("No district number $number");
    Districts::get($number);
  }

  /**
   * Districts are found by Finnish or Swedish name, ignoring case and dashes.
   */
  #[TestWith(['Kallio', 11])]
  #[TestWith(['Berghäll', 11])]
  #[TestWith(['KALLIO', 11])]
  #[TestWith(['  kallio ', 11])]
  #[TestWith(['Etu-Töölö', 13])]
  #[TestWith(['etu töölö', 13])]
  #[TestWith(['Främre Tölö', 13])]
  #[TestWith(['främretölö', 13])]
  #[TestWith(['Mustikkamaa–Korkeasaari', 19])]
  #[TestWith(['Östersundom', 55])]
  #[TestWith(['Helsinki', NULL])]
  #[TestWith(['Kallion', NULL])]
  #[TestWith(['', NULL])]
  public function testNumberFromName(string $name, ?int $expected): void {
    $this->assertSame($expected, Districts::numberFromName($name));
  }

  /**
   * Every name in the table maps back to its own number.
   */
  public function testNumberFromEveryName(): void {
    foreach (Districts::NAMES as $number => [$fi, $sv]) {
      $this->assertSame($number, Districts::numberFromName($fi), $fi);
      $this->assertSame($number, Districts::numberFromName($sv), $sv);
    }
  }

  /**
   * Register values are converted to district numbers.
   */
  #[TestWith(['047', 47])]
  #[TestWith(['2', 2])]
  #[TestWith([2, 2])]
  #[TestWith([' 11 ', 11])]
  public function testNormalize(string|int $value, int $expected): void {
    $this->assertSame($expected, Districts::normalize($value));
  }

  /**
   * Values that are not districts give NULL.
   */
  #[TestWith(['000'])]
  #[TestWith(['099'])]
  #[TestWith(['91-049'])]
  #[TestWith(['412'])]
  #[TestWith(['0'])]
  #[TestWith([0])]
  #[TestWith([60])]
  #[TestWith([-3])]
  #[TestWith([''])]
  #[TestWith(['abc'])]
  #[TestWith(['1234'])]
  #[TestWith(['11a'])]
  #[TestWith(['-11'])]
  #[TestWith(['92-011'])]
  public function testNormalizeInvalid(string|int $value): void {
    $this->assertNull(Districts::normalize($value));
  }

}
