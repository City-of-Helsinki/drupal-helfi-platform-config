<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\helfi_ai\District\Districts;
use Drupal\helfi_ai\District\NameRegister;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesMethod;

/**
 * Tests the Helsinki district table.
 */
#[Group('helfi_ai')]
#[CoversClass(Districts::class)]
#[UsesMethod(NameRegister::class, 'normalizeName')]
class DistrictsTest extends UnitTestCase {

  /**
   * Districts 1–59 are found by each of their names.
   */
  public function testEveryName(): void {
    $this->assertSame(range(1, 59), array_keys(Districts::NAMES));

    foreach (Districts::NAMES as $number => [$fi, $sv]) {
      $this->assertSame($number, Districts::numberFromName($fi), $fi);
      $this->assertSame($number, Districts::numberFromName($sv), $sv);
    }
  }

  /**
   * Names and register values are converted to district numbers.
   */
  #[DataProvider('conversionProvider')]
  public function testConversion(callable $convert, string $value, ?int $expected): void {
    $this->assertSame($expected, $convert($value));
  }

  /**
   * Data provider for testConversion().
   *
   * @return array<string, array{callable(string): ?int, string, int|null}>
   *   The conversion, the value and the expected district.
   */
  public static function conversionProvider(): array {
    return [
      'name, case and spaces ignored' => [Districts::numberFromName(...), '  etu töölö ', 13],
      'name, dashes ignored' => [Districts::numberFromName(...), 'Mustikkamaa–Korkeasaari', 19],
      'inflected name' => [Districts::numberFromName(...), 'Kallion', NULL],
      'zero-padded value' => [Districts::normalize(...), '047', 47],
      'not a number' => [Districts::normalize(...), '11a', NULL],
      'register village' => [Districts::normalize(...), '412', NULL],
    ];
  }

}
