<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\helfi_ai\District\DistrictGuesser;
use Drupal\helfi_ai\District\DistrictResolver;
use Drupal\helfi_ai\District\Evidence;
use Drupal\helfi_ai\District\MentionRole;
use Drupal\helfi_ai\District\MentionType;
use Drupal\helfi_ai\District\PlaceMention;
use Drupal\helfi_ai\District\ResolvedDistricts;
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
 * Tests guessing districts from a text.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuesser::class)]
class DistrictGuesserTest extends UnitTestCase {

  /**
   * A text that must never end up in a log message.
   */
  private const string SECRET_TEXT = 'Kaivotyöt Mannerheimintie 5 salainen-merkkijono';

  /**
   * The request time.
   */
  private const int NOW = 1765800000;

  /**
   * The client mock.
   */
  private TextServicesClientInterface&MockObject $client;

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
   * The configured threshold value.
   */
  private mixed $threshold = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->client = $this->createMock(TextServicesClientInterface::class);
    $this->resolver = $this->createMock(DistrictResolver::class);
    $this->logger = $this->createMock(LoggerInterface::class);
  }

  /**
   * Creates the guesser.
   */
  private function createGuesser(): DistrictGuesser {
    $config = $this->createMock(ImmutableConfig::class);
    $config->method('get')
      ->willReturnCallback(fn (string $key) => $key === 'district_guess.threshold' ? $this->threshold : NULL);
    $configFactory = $this->createMock(ConfigFactoryInterface::class);
    $configFactory->method('get')->with('helfi_ai.settings')->willReturn($config);

    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(self::NOW);

    return new DistrictGuesser($this->client, $this->resolver, $configFactory, $time, $this->logger);
  }

  /**
   * Makes the client answer with the given responses, recording the requests.
   *
   * @param \Drupal\helfi_ai\TextServices\TextServicesResponse ...$responses
   *   The responses, in call order.
   */
  private function respond(TextServicesResponse ...$responses): void {
    $this->client->expects($this->exactly(count($responses)))
      ->method('send')
      ->willReturnCallback(function (TextServicesRequest $request) use (&$responses): TextServicesResponse {
        $this->requests[] = $request;
        return array_shift($responses);
      });
  }

  /**
   * Creates a place-relevance response.
   *
   * @param mixed $probability
   *   The probability.
   *
   * @return \Drupal\helfi_ai\TextServices\TextServicesResponse
   *   The response.
   */
  private static function relevance(mixed $probability): TextServicesResponse {
    return new TextServicesResponse(NULL, ['place' => ['noul' => $probability]]);
  }

  /**
   * Creates a place-mentions response.
   *
   * @param list<mixed> $mentions
   *   The mention items.
   *
   * @return \Drupal\helfi_ai\TextServices\TextServicesResponse
   *   The response.
   */
  private static function mentions(array $mentions): TextServicesResponse {
    return new TextServicesResponse(NULL, ['mentions' => $mentions]);
  }

  /**
   * A valid place-mentions item.
   *
   * @return array<string, string|null>
   *   The item.
   */
  private static function mentionItem(): array {
    return [
      'text' => 'Mannerheimintie 5',
      'base_form' => 'Mannerheimintie',
      'type' => 'address',
      'number' => '5',
      'role' => 'subject',
    ];
  }

  /**
   * Tests that a text below the threshold is not sent to place-mentions.
   */
  public function testBelowThreshold(): void {
    $this->respond(self::relevance(0.1));
    $this->resolver->expects($this->never())->method('resolve');

    $guess = $this->createGuesser()->guess(self::SECRET_TEXT, 'fi');

    $this->assertCount(1, $this->requests);
    $this->assertSame(Service::PlaceRelevance, $this->requests[0]->service);
    $this->assertSame(self::SECRET_TEXT, $this->requests[0]->text);
    $this->assertSame('fi', $this->requests[0]->langcode);
    $this->assertNull($this->requests[0]->jsonSchema);

    $this->assertSame([], $guess->districts);
    $this->assertSame([], $guess->evidence);
    $this->assertSame(0.1, $guess->relevance);
    $this->assertSame(DistrictGuesser::VERSION, $guess->version);
    $this->assertSame(self::NOW, $guess->generated->getTimestamp());
  }

  /**
   * Tests a text above the threshold.
   */
  public function testAboveThreshold(): void {
    $this->respond(self::relevance(0.9), self::mentions([self::mentionItem()]));
    $evidence = [new Evidence('Mannerheimintie 5', 'address', [4], 'address')];

    $this->resolver->expects($this->once())
      ->method('resolve')
      ->with($this->callback(function (array $mentions): bool {
        $this->assertEquals([
          new PlaceMention('Mannerheimintie 5', 'Mannerheimintie', MentionType::Address, '5', MentionRole::Subject),
        ], $mentions);
        return TRUE;
      }))
      ->willReturn(new ResolvedDistricts([4], $evidence));

    $guess = $this->createGuesser()->guess(self::SECRET_TEXT, 'sv');

    $this->assertCount(2, $this->requests);
    $this->assertSame(Service::PlaceMentions, $this->requests[1]->service);
    $this->assertSame(self::SECRET_TEXT, $this->requests[1]->text);
    $this->assertSame('sv', $this->requests[1]->langcode);
    $this->assertSame(DistrictGuesser::MENTIONS_SCHEMA, $this->requests[1]->jsonSchema);

    $this->assertSame([4], $guess->numbers());
    $this->assertSame('Kamppi', $guess->districts[0]->nameFi);
    $this->assertSame($evidence, $guess->evidence);
    $this->assertSame(0.9, $guess->relevance);
    $this->assertSame(DistrictGuesser::VERSION, $guess->version);
  }

  /**
   * Tests that an integer relevance is accepted.
   */
  public function testIntegerRelevance(): void {
    $this->respond(self::relevance(1), self::mentions([]));
    $this->resolver->method('resolve')->willReturn(new ResolvedDistricts([], []));

    $guess = $this->createGuesser()->guess('Teksti', 'fi');

    $this->assertSame(1.0, $guess->relevance);
    $this->assertSame([], $guess->districts);
  }

  /**
   * Tests the threshold setting.
   *
   * @param mixed $configured
   *   The configured value.
   * @param float $expected
   *   The expected threshold.
   */
  #[TestWith([NULL, DistrictGuesser::DEFAULT_THRESHOLD])]
  #[TestWith(['not a number', DistrictGuesser::DEFAULT_THRESHOLD])]
  #[TestWith([0.7, 0.7])]
  #[TestWith(['0.25', 0.25])]
  #[TestWith([0, 0.0])]
  public function testThreshold(mixed $configured, float $expected): void {
    $this->threshold = $configured;

    $this->assertSame($expected, $this->createGuesser()->threshold());
  }

  /**
   * Tests that the configured threshold decides whether mentions are fetched.
   */
  public function testThresholdOverride(): void {
    $this->threshold = 0.95;
    $this->respond(self::relevance(0.9));
    $this->resolver->expects($this->never())->method('resolve');

    $guess = $this->createGuesser()->guess('Teksti', 'fi');

    $this->assertSame([], $guess->districts);
    $this->assertSame(0.9, $guess->relevance);
  }

  /**
   * Tests that a relevance equal to the threshold passes.
   */
  public function testRelevanceAtThreshold(): void {
    $this->respond(self::relevance(DistrictGuesser::DEFAULT_THRESHOLD), self::mentions([]));
    $this->resolver->expects($this->once())->method('resolve')->willReturn(new ResolvedDistricts([], []));

    $this->createGuesser()->guess('Teksti', 'fi');
  }

  /**
   * Tests that an empty text makes no calls.
   */
  public function testEmptyText(): void {
    $this->client->expects($this->never())->method('send');
    $this->resolver->expects($this->never())->method('resolve');

    $guess = $this->createGuesser()->guess("  \n\t ", 'fi');

    $this->assertSame([], $guess->districts);
    $this->assertNull($guess->relevance);
    $this->assertSame(DistrictGuesser::VERSION, $guess->version);
  }

  /**
   * Tests that a long text is truncated.
   *
   * @param float $relevance
   *   The place relevance: below or above the threshold.
   */
  #[TestWith([0.1])]
  #[TestWith([0.9])]
  public function testTruncation(float $relevance): void {
    $above = $relevance >= DistrictGuesser::DEFAULT_THRESHOLD;
    $this->respond(self::relevance($relevance), ...($above ? [self::mentions([])] : []));
    $this->resolver->method('resolve')->willReturn(new ResolvedDistricts([], []));

    // Multibyte characters: the limit is in characters, not bytes.
    $text = '  ' . str_repeat('ä', TextServicesGenerator::MAX_CONTENT_LENGTH + 10) . '  ';
    $this->createGuesser()->guess($text, 'fi');

    $expected = str_repeat('ä', TextServicesGenerator::MAX_CONTENT_LENGTH);
    foreach ($this->requests as $request) {
      $this->assertSame($expected, $request->text);
    }
    $this->assertCount($above ? 2 : 1, $this->requests);
  }

  /**
   * Tests that the text is trimmed but not truncated at the limit.
   */
  public function testTextAtLimit(): void {
    $this->respond(self::relevance(0.0));

    $text = str_repeat('a', TextServicesGenerator::MAX_CONTENT_LENGTH);
    $this->createGuesser()->guess(" $text ", 'fi');

    $this->assertSame($text, $this->requests[0]->text);
  }

  /**
   * Tests an invalid place-relevance response.
   *
   * @param array<mixed>|null $data
   *   The response data.
   */
  #[TestWith([NULL])]
  #[TestWith([[]])]
  #[TestWith([['place' => []]])]
  #[TestWith([['place' => ['noul' => '0.9']]])]
  #[TestWith([['place' => ['noul' => NULL]]])]
  public function testInvalidRelevance(?array $data): void {
    $this->respond(new TextServicesResponse(NULL, $data));
    $this->resolver->expects($this->never())->method('resolve');

    $this->expectException(TextServicesException::class);
    $this->createGuesser()->guess('Teksti', 'fi');
  }

  /**
   * Tests an invalid place-mentions response.
   *
   * @param array<mixed>|null $data
   *   The response data.
   */
  #[TestWith([NULL])]
  #[TestWith([['mentions' => 'none']])]
  #[TestWith([['other' => []]])]
  public function testInvalidMentionsResponse(?array $data): void {
    $this->respond(self::relevance(0.9), new TextServicesResponse(NULL, $data));
    $this->resolver->expects($this->never())->method('resolve');

    $this->expectException(TextServicesException::class);
    $this->createGuesser()->guess('Teksti', 'fi');
  }

  /**
   * Tests that client errors propagate.
   */
  public function testClientException(): void {
    $exception = new TextServicesException('Service unavailable');
    $this->client->expects($this->once())->method('send')->willThrowException($exception);
    $this->resolver->expects($this->never())->method('resolve');

    try {
      $this->createGuesser()->guess('Teksti', 'fi');
      $this->fail('No exception thrown');
    }
    catch (TextServicesException $e) {
      $this->assertSame($exception, $e);
    }
  }

  /**
   * Tests that invalid mentions are skipped with a warning.
   */
  public function testInvalidMentionsSkipped(): void {
    $this->respond(self::relevance(0.9), self::mentions([
      'not an array',
      array_merge(self::mentionItem(), ['type' => 'unknown']),
      array_merge(self::mentionItem(), ['role' => 'other']),
      array_merge(self::mentionItem(), ['number' => 5]),
      self::mentionItem(),
    ]));
    $this->logger->expects($this->exactly(4))
      ->method('warning')
      ->with('Skipped an invalid place mention.');
    $this->resolver->expects($this->once())
      ->method('resolve')
      ->with($this->callback(fn (array $mentions) => count($mentions) === 1 && $mentions[0] instanceof PlaceMention))
      ->willReturn(new ResolvedDistricts([], []));

    $this->createGuesser()->guess('Teksti', 'fi');
  }

  /**
   * Tests that the log never contains the text or the mentions.
   *
   * @param float $relevance
   *   The place relevance.
   */
  #[TestWith([0.1])]
  #[TestWith([0.9])]
  public function testLogWithoutText(float $relevance): void {
    $responses = [self::relevance($relevance)];
    if ($relevance >= DistrictGuesser::DEFAULT_THRESHOLD) {
      $responses[] = self::mentions([self::mentionItem()]);
    }
    $this->respond(...$responses);
    $this->resolver->method('resolve')
      ->willReturn(new ResolvedDistricts([4], [new Evidence('Mannerheimintie 5', 'address', [4], 'address')]));

    $rendered = '';
    $this->logger->expects($this->once())
      ->method('info')
      ->willReturnCallback(function (string|\Stringable $message, array $context) use (&$rendered): void {
        $rendered = strtr((string) $message, array_map(fn (mixed $value): string => (string) $value, $context));
      });

    $guess = $this->createGuesser()->guess(self::SECRET_TEXT, 'fi');
    $this->assertSame($relevance, $guess->relevance);

    $this->assertStringContainsString('relevance ' . $relevance, $rendered);
    foreach (['salainen-merkkijono', 'Mannerheimintie', 'Kaivotyöt'] as $secret) {
      $this->assertStringNotContainsString($secret, $rendered);
    }
  }

}
