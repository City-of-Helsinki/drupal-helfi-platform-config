<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\helfi_ai\District\KarttaWfsClient;
use Drupal\helfi_ai\District\NameEntry;
use Drupal\helfi_ai\District\NameRegister;
use Drupal\helfi_ai\District\WfsException;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\helfi_api_base\Traits\ApiTestTrait;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\LoggerInterface;

/**
 * Tests the name register.
 */
#[Group('helfi_ai')]
#[CoversClass(NameRegister::class)]
#[UsesClass(KarttaWfsClient::class)]
#[UsesClass(NameEntry::class)]
class NameRegisterTest extends UnitTestCase {

  use ApiTestTrait;

  /**
   * Request history.
   *
   * @var array<int, array{request: \Psr\Http\Message\RequestInterface, options: array<string, mixed>}>
   */
  private array $history = [];

  /**
   * The current request time.
   */
  private int $now = 1765000000;

  /**
   * The request time, when it differs from the current time.
   */
  private ?int $requestTime = NULL;

  /**
   * The cache, shared by the registers of one test.
   */
  private MemoryBackend $cache;

  /**
   * The time service.
   */
  private TimeInterface $time;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturnCallback(fn () => $this->requestTime ?? $this->now);
    $time->method('getCurrentTime')->willReturnCallback(fn () => $this->now);
    $this->time = $time;
    $this->cache = new MemoryBackend($this->time);
  }

  /**
   * Creates a register whose WFS client returns the given responses.
   *
   * @param array<\Psr\Http\Message\ResponseInterface|\GuzzleHttp\Exception\GuzzleException> $responses
   *   The responses.
   * @param \Psr\Log\LoggerInterface|null $logger
   *   The logger, or NULL for a dummy.
   *
   * @return \Drupal\helfi_ai\District\NameRegister
   *   The register.
   */
  private function createRegister(array $responses, ?LoggerInterface $logger = NULL): NameRegister {
    return new NameRegister(
      new KarttaWfsClient($this->createMockHistoryMiddlewareHttpClient($this->history, $responses)),
      $this->cache,
      $this->time,
      $logger ?? $this->createMock(LoggerInterface::class),
    );
  }

  /**
   * Gets a response with the name register fixture.
   *
   * @return \GuzzleHttp\Psr7\Response
   *   The response.
   */
  private function registerResponse(): Response {
    return new Response(200, [], (string) file_get_contents(__DIR__ . '/../../../fixtures/district/name-register.json'));
  }

  /**
   * Names are found in Finnish and Swedish, ignoring case, spaces and dashes.
   *
   * @param string $name
   *   The name looked up.
   * @param list<int> $districts
   *   The expected districts.
   * @param bool $specific
   *   Whether the name is expected to be an area.
   */
  #[TestWith(['Karhupuisto', [11], FALSE])]
  #[TestWith(['karhupuisto', [11], FALSE])]
  #[TestWith(['KARHU-PUISTO', [11], FALSE])]
  #[TestWith(['Björnparken', [11], FALSE])]
  #[TestWith(['björn parken', [11], FALSE])]
  #[TestWith(['Mäkelänkatu', [11, 12, 22], FALSE])]
  #[TestWith(['Backasgatan', [11, 12, 22], FALSE])]
  #[TestWith(['Mannerheimvägen', [2, 4, 13, 14, 15, 29], FALSE])]
  #[TestWith(['Ultunantie', [59], FALSE])]
  #[TestWith(['Kontula', [47], TRUE])]
  #[TestWith(['Gårdsbacka', [47], TRUE])]
  #[TestWith(['Ensam', [52], FALSE])]
  public function testLookup(string $name, array $districts, bool $specific): void {
    $entry = $this->createRegister([$this->registerResponse()])->lookup($name);

    $this->assertEquals(new NameEntry($districts, $specific), $entry);
  }

  /**
   * Unknown names and names outside any district give NULL.
   */
  #[TestWith(['Olematon tie'])]
  #[TestWith(['Itäinen Saaristo'])]
  #[TestWith([''])]
  public function testLookupNotFound(string $name): void {
    $this->assertNull($this->createRegister([$this->registerResponse()])->lookup($name));
  }

  /**
   * A name in several register rows lies in all of their districts.
   */
  public function testDuplicateNamesAreUnioned(): void {
    $register = $this->createRegister([$this->registerResponse()]);

    $this->assertEquals(new NameEntry([49, 54], FALSE), $register->lookup('Rantatie'));
    // The Swedish name is only on one of the rows.
    $this->assertEquals(new NameEntry([54], FALSE), $register->lookup('Strandvägen'));
  }

  /**
   * Only names in force are requested, without geometries.
   */
  public function testRequest(): void {
    $this->createRegister([$this->registerResponse()])->lookup('Kallio');

    $this->assertCount(1, $this->history);
    parse_str($this->history[0]['request']->getUri()->getQuery(), $query);
    $this->assertSame('avoindata:' . NameRegister::LAYER, $query['typeName']);
    $this->assertSame("olotila_selite = 'Voimassa oleva'", $query['CQL_FILTER']);
    $this->assertSame('nimi_suomi,nimi_ruotsi,laji_selite,nimikategoria', $query['propertyName']);
  }

  /**
   * The register is read once per process and then from the cache.
   */
  public function testCaching(): void {
    $register = $this->createRegister([$this->registerResponse()]);
    $register->lookup('Karhupuisto');
    $register->lookup('Kontula');
    $this->assertCount(1, $this->history);

    // The cache entry expires after a week.
    $cached = $this->cache->get('helfi_ai:district:names:v1');
    $this->assertNotFalse($cached);
    $this->assertSame($this->now + 604800, $cached->expire);

    // A new process reads the cache, without HTTP.
    $register = $this->createRegister([]);
    $this->assertEquals(new NameEntry([11], FALSE), $register->lookup('Karhupuisto'));
    $this->assertCount(1, $this->history);
  }

  /**
   * The cache entry expires relative to the current time.
   *
   * The request time stays frozen in a long-running process such as a queue
   * runner.
   */
  public function testCacheExpiryUsesCurrentTime(): void {
    $this->requestTime = $this->now - 7200;
    $this->createRegister([$this->registerResponse()])->lookup('Karhupuisto');

    $cached = $this->cache->get('helfi_ai:district:names:v1');
    $this->assertNotFalse($cached);
    $this->assertSame($this->now + 604800, $cached->expire);
  }

  /**
   * The index is kept in memory, even after the cache is cleared.
   */
  public function testMemoization(): void {
    $register = $this->createRegister([$this->registerResponse()]);
    $register->lookup('Karhupuisto');
    $this->cache->deleteAll();

    $this->assertEquals(new NameEntry([47], TRUE), $register->lookup('Kontula'));
    $this->assertCount(1, $this->history);
  }

  /**
   * An expired index is rebuilt when the register can be read.
   */
  public function testExpiredCacheIsRebuilt(): void {
    $this->createRegister([$this->registerResponse()])->lookup('Karhupuisto');
    $this->now += 604801;

    $register = $this->createRegister([$this->registerResponse()]);
    $this->assertEquals(new NameEntry([11], FALSE), $register->lookup('Karhupuisto'));
    $this->assertCount(2, $this->history);
    $cached = $this->cache->get('helfi_ai:district:names:v1');
    $this->assertNotFalse($cached);
    $this->assertSame($this->now + 604800, $cached->expire);
  }

  /**
   * An expired index is used when the register cannot be read.
   */
  #[TestWith([503, ''])]
  #[TestWith([200, '{"type":"FeatureCollection","features":[]}'])]
  public function testExpiredCacheIsUsedOnFailure(int $status, string $body): void {
    $this->createRegister([$this->registerResponse()])->lookup('Karhupuisto');
    $this->now += 604801;

    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())
      ->method('warning')
      ->with($this->stringContains('expired name register'));
    $register = $this->createRegister([new Response($status, [], $body)], $logger);

    $this->assertEquals(new NameEntry([11], FALSE), $register->lookup('Karhupuisto'));
    $this->assertCount(2, $this->history);
  }

  /**
   * Without a cached index, a register failure throws.
   */
  #[TestWith([503, '', 'HTTP 503'])]
  #[TestWith([200, '{"type":"FeatureCollection","features":[]}', 'The name register is empty'])]
  public function testFailureWithoutCache(int $status, string $body, string $message): void {
    $register = $this->createRegister([new Response($status, [], $body)]);

    $this->expectException(WfsException::class);
    $this->expectExceptionMessage($message);
    $register->lookup('Karhupuisto');
  }

  /**
   * Names are normalized for lookups.
   */
  #[TestWith(['Etu-Töölö', 'etutöölö'])]
  #[TestWith(["Främre \t Tölö", 'främretölö'])]
  #[TestWith(['Mustikkamaa–Korkeasaari', 'mustikkamaakorkeasaari'])]
  #[TestWith(['ÅSHÖJDEN', 'åshöjden'])]
  public function testNormalizeName(string $name, string $expected): void {
    $this->assertSame($expected, NameRegister::normalizeName($name));
  }

  /**
   * District numbers are read from a name category.
   *
   * @param string $category
   *   The category.
   * @param list<int> $expected
   *   The expected districts.
   */
  #[TestWith(['59  ULTUNA', [59]])]
  #[TestWith(['11 KALLIO, 12 ALPPIHARJU, Hämeen paikannimet', [11, 12]])]
  #[TestWith(['1 KRUUNUNHAKA,2 KLUUVI', [1, 2]])]
  #[TestWith(['Merialueet', []])]
  #[TestWith(['', []])]
  #[TestWith(['60 EI KAUPUNGINOSA, 0 MERI', []])]
  #[TestWith(['11 kallio', []])]
  #[TestWith(['Hämeen paikannimet 11 KALLIO', []])]
  public function testDistrictsFromCategory(string $category, array $expected): void {
    $this->assertSame($expected, NameRegister::districtsFromCategory($category));
  }

}
