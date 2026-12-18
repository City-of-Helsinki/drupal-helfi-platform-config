<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\helfi_ai\District\DistrictGuesser;
use Drupal\helfi_ai\District\DistrictResolver;
use Drupal\helfi_ai\Service\TextServicesGenerator;
use Drupal\helfi_ai\TextServices\Service;
use Drupal\helfi_ai\TextServices\TextServicesClientInterface;
use Drupal\helfi_ai\TextServices\TextServicesException;
use Drupal\helfi_ai\TextServices\TextServicesRequest;
use Drupal\helfi_ai\TextServices\TextServicesResponse;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

/**
 * Tests guessing the district of a text.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuesser::class)]
class DistrictGuesserTest extends UnitTestCase {

  /**
   * A valid place-mentions item.
   */
  private const array MENTION = [
    'text' => 'Mannerheimintie 5',
    'base_form' => 'Mannerheimintie',
    'type' => 'address',
    'number' => '5',
    'role' => 'subject',
  ];

  /**
   * The resolver mock.
   */
  private DistrictResolver&MockObject $resolver;

  /**
   * The logger mock.
   */
  private LoggerInterface&MockObject $logger;

  /**
   * The requests sent to the client.
   *
   * @var list<\Drupal\helfi_ai\TextServices\TextServicesRequest>
   */
  private array $requests = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->resolver = $this->createMock(DistrictResolver::class);
    $this->logger = $this->createMock(LoggerInterface::class);
  }

  /**
   * Guesses with the client answering the given response data in order.
   *
   * @param list<array<mixed>|null> $responses
   *   The response data.
   * @param string $text
   *   The text.
   *
   * @return int|null
   *   The guess.
   */
  private function guess(array $responses, string $text = 'Teksti'): ?int {
    $client = $this->createMock(TextServicesClientInterface::class);
    $client->expects($this->exactly(count($responses)))
      ->method('send')
      ->willReturnCallback(function (TextServicesRequest $request) use (&$responses): TextServicesResponse {
        $this->requests[] = $request;
        return new TextServicesResponse(NULL, array_shift($responses));
      });

    return (new DistrictGuesser($client, $this->resolver, $this->logger))->guess($text, 'sv');
  }

  /**
   * A text below the threshold is cut to length and not sent to mentions.
   */
  public function testBelowThreshold(): void {
    $this->resolver->expects($this->never())->method('resolve');
    $text = str_repeat('ä', TextServicesGenerator::MAX_CONTENT_LENGTH);

    $this->assertNull($this->guess([['place' => ['noul' => 0.39]]], $text . 'ä'));
    $this->assertEquals([new TextServicesRequest(Service::PlaceRelevance, $text, 'sv')], $this->requests);
    // Above the threshold, no subject mentions means no resolving.
    $incidental = ['mentions' => [['role' => 'incidental'] + self::MENTION]];
    $this->assertNull($this->guess([['place' => ['noul' => 0.9]], $incidental]));
  }

  /**
   * At the threshold, the subject mentions are resolved; the log has no text.
   */
  public function testAboveThreshold(): void {
    $this->resolver->expects($this->once())
      ->method('resolve')
      ->with([
        ['base_form' => 'Mannerheimintie', 'type' => 'address', 'number' => NULL],
        ['base_form' => 'Mannerheimintie', 'type' => 'address', 'number' => '5'],
      ])
      ->willReturn(4);
    $this->logger->expects($this->once())
      ->method('info')
      ->willReturnCallback(fn (string $message, array $context) => $this->assertSame(
        'District guess: relevance 0.4, 2 mentions, district 4.',
        strtr($message, $context),
      ));

    $mentions = [
      'not an array',
      ['type' => 'unknown'] + self::MENTION,
      ['role' => 'incidental'] + self::MENTION,
      ['number' => 5] + self::MENTION,
      ['number' => NULL] + self::MENTION,
      self::MENTION,
    ];
    $this->assertSame(4, $this->guess([['place' => ['noul' => DistrictGuesser::THRESHOLD]], ['mentions' => $mentions]]));
    $this->assertEquals(
      new TextServicesRequest(Service::PlaceMentions, 'Teksti', 'sv', DistrictGuesser::MENTIONS_SCHEMA),
      $this->requests[1],
    );
  }

  /**
   * Invalid responses throw.
   *
   * @param list<array<mixed>|null> $responses
   *   The response data.
   */
  #[TestWith([[['place' => ['noul' => '0.9']]]])]
  #[TestWith([[['place' => ['noul' => 0.9]], ['mentions' => 'none']]])]
  public function testInvalidResponse(array $responses): void {
    $this->expectException(TextServicesException::class);
    $this->guess($responses);
  }

}
