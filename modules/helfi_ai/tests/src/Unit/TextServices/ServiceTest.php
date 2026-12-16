<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\TextServices;

use Drupal\helfi_ai\TextServices\Service;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Tests the Helfi Text Services service enum.
 */
#[Group('helfi_ai')]
#[CoversClass(Service::class)]
class ServiceTest extends UnitTestCase {

  /**
   * Only the place-relevance service is a Decision service.
   */
  #[TestWith([Service::Tone, FALSE])]
  #[TestWith([Service::Summarize, FALSE])]
  #[TestWith([Service::SeoTitles, FALSE])]
  #[TestWith([Service::PlaceRelevance, TRUE])]
  #[TestWith([Service::PlaceMentions, FALSE])]
  public function testIsDecision(Service $service, bool $expected): void {
    $this->assertSame($expected, $service->isDecision());
  }

}
