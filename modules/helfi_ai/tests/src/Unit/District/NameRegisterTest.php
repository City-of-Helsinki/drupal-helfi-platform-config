<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\helfi_ai\District\Districts;
use Drupal\helfi_ai\District\KarttaWfsClient;
use Drupal\helfi_ai\District\NameRegister;
use Drupal\helfi_ai\District\WfsException;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\helfi_api_base\Traits\ApiTestTrait;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Tests the name register.
 */
#[Group('helfi_ai')]
#[CoversClass(NameRegister::class)]
#[UsesClass(Districts::class)]
#[UsesClass(KarttaWfsClient::class)]
class NameRegisterTest extends UnitTestCase {

  use ApiTestTrait;

  /**
   * The current time.
   */
  private const int NOW = 1765000000;

  /**
   * Request history.
   *
   * @var array<int, array{request: \Psr\Http\Message\RequestInterface, options: array<string, mixed>}>
   */
  private array $history = [];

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

    $this->time = $this->createMock(TimeInterface::class);
    $this->time->method('getCurrentTime')->willReturn(self::NOW);
    $this->cache = new MemoryBackend($this->time);
  }

  /**
   * Creates a register whose WFS client returns the given responses.
   *
   * @param list<\Psr\Http\Message\ResponseInterface> $responses
   *   The responses.
   *
   * @return \Drupal\helfi_ai\District\NameRegister
   *   The register.
   */
  private function createRegister(array $responses): NameRegister {
    return new NameRegister(
      new KarttaWfsClient($this->createMockHistoryMiddlewareHttpClient($this->history, $responses)),
      $this->cache,
      $this->time,
    );
  }

  /**
   * Names resolve to the districts of their category, from one cached request.
   */
  public function testLookup(): void {
    $register = $this->createRegister([
      new Response(200, [], (string) file_get_contents(__DIR__ . '/../../../fixtures/district/name-register.json')),
    ]);
    $expected = [
      'KARHU-PUISTO' => [[11], FALSE],
      'björn parken' => [[11], FALSE],
      'Mäkelänkatu' => [[11, 12, 22], FALSE],
      'Gårdsbacka' => [[47], TRUE],
      'Rantatie' => [[49, 54], FALSE],
      'Ensam' => [[52], FALSE],
      'Hämeenpolku' => NULL,
      'Meriselkä' => NULL,
      'Olematon tie' => NULL,
    ];
    foreach ($expected as $name => $districts) {
      $this->assertSame($districts, $register->lookup($name), $name);
    }

    parse_str($this->history[0]['request']->getUri()->getQuery(), $query);
    $this->assertSame("olotila_selite = 'Voimassa oleva'", $query['CQL_FILTER']);
    $cached = $this->cache->get('helfi_ai:district:names:v1');
    $this->assertSame(self::NOW + 604800, $cached ? $cached->expire : NULL);
    $this->assertSame([[11], FALSE], $this->createRegister([])->lookup('Karhupuisto'));
    $this->cache->deleteAll();
    $this->assertSame([[47], TRUE], $register->lookup('Kontula'));
    $this->assertCount(1, $this->history);
  }

  /**
   * An empty register throws.
   */
  public function testEmptyRegister(): void {
    $this->expectException(WfsException::class);
    $this->expectExceptionMessage('The name register is empty');
    $this->createRegister([new Response(200, [], '{"type":"FeatureCollection","features":[]}')])->lookup('Karhupuisto');
  }

}
