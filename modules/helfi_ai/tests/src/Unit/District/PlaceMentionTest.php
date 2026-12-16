<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\helfi_ai\District\MentionRole;
use Drupal\helfi_ai\District\MentionType;
use Drupal\helfi_ai\District\PlaceMention;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Tests the place mention value object.
 */
#[Group('helfi_ai')]
#[CoversClass(PlaceMention::class)]
#[UsesClass(MentionType::class)]
#[UsesClass(MentionRole::class)]
class PlaceMentionTest extends UnitTestCase {

  /**
   * A valid response item becomes a mention.
   */
  public function testFromArray(): void {
    $mention = PlaceMention::fromArray([
      'text' => 'Mannerheimintiellä 11–13',
      'base_form' => 'Mannerheimintie',
      'type' => 'address',
      'number' => '11-13',
      'role' => 'subject',
    ]);

    $this->assertSame('Mannerheimintiellä 11–13', $mention->text);
    $this->assertSame('Mannerheimintie', $mention->baseForm);
    $this->assertSame(MentionType::Address, $mention->type);
    $this->assertSame('11-13', $mention->number);
    $this->assertSame(MentionRole::Subject, $mention->role);
  }

  /**
   * The number is optional.
   */
  public function testFromArrayWithoutNumber(): void {
    $mention = PlaceMention::fromArray([
      'text' => 'Kalliossa',
      'base_form' => 'Kallio',
      'type' => 'district_name',
      'role' => 'incidental',
    ]);

    $this->assertNull($mention->number);
    $this->assertSame(MentionType::DistrictName, $mention->type);
    $this->assertSame(MentionRole::Incidental, $mention->role);
  }

  /**
   * An invalid response item throws.
   *
   * @param array<string, mixed> $override
   *   Values that replace or, when NULL, remove keys of a valid item.
   */
  #[TestWith([['type' => 'city']])]
  #[TestWith([['role' => 'main']])]
  #[TestWith([['type' => NULL]])]
  #[TestWith([['role' => NULL]])]
  #[TestWith([['type' => 1]])]
  #[TestWith([['text' => NULL]])]
  #[TestWith([['base_form' => NULL]])]
  #[TestWith([['text' => 42]])]
  #[TestWith([['number' => 11]])]
  public function testFromArrayInvalid(array $override): void {
    $data = array_filter([
      'text' => 'Kalliossa',
      'base_form' => 'Kallio',
      'type' => 'district_name',
      'number' => NULL,
      'role' => 'subject',
      ...$override,
    ], fn (mixed $value): bool => $value !== NULL);

    $this->expectException(\InvalidArgumentException::class);
    $this->expectExceptionMessage('Invalid place mention');
    PlaceMention::fromArray($data);
  }

}
