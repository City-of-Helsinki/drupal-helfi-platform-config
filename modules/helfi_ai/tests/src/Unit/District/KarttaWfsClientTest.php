<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\helfi_ai\District\KarttaWfsClient;
use Drupal\helfi_ai\District\WfsException;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\helfi_api_base\Traits\ApiTestTrait;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the kartta.hel.fi WFS client.
 */
#[Group('helfi_ai')]
#[CoversClass(KarttaWfsClient::class)]
class KarttaWfsClientTest extends UnitTestCase {

  use ApiTestTrait;

  /**
   * A filter that contains a place name from a document.
   */
  private const string FILTER = "katuosoite = 'Salainen katu 5'";

  /**
   * Request history.
   *
   * @var array<int, array{request: \Psr\Http\Message\RequestInterface, options: array<string, mixed>}>
   */
  private array $history = [];

  /**
   * Creates a client that returns the given response.
   */
  private function createClient(Response|ConnectException $response): KarttaWfsClient {
    return new KarttaWfsClient($this->createMockHistoryMiddlewareHttpClient($this->history, [$response]));
  }

  /**
   * A request asks for the layer, properties and quoted filter as JSON.
   */
  public function testGetFeatures(): void {
    $body = json_encode([
      'type' => 'FeatureCollection',
      'features' => [
        ['type' => 'Feature', 'properties' => ['kaupunginosa_tunnus' => '047']],
        ['type' => 'Feature', 'geometry' => NULL],
        'not a feature',
      ],
    ]);
    $filter = 'katuosoite = ' . KarttaWfsClient::quote("O'Brienin katu 1");

    $rows = $this->createClient(new Response(200, [], (string) $body))
      ->getFeatures('Osoiteluettelo_piste_rekisteritiedot', $filter, ['kaupunginosa_tunnus', 'katuosoite']);

    $this->assertSame([['kaupunginosa_tunnus' => '047']], $rows);
    $request = $this->history[0]['request'];
    $this->assertSame(KarttaWfsClient::BASE_URL, (string) $request->getUri()->withQuery(''));
    parse_str($request->getUri()->getQuery(), $query);
    $this->assertSame([
      'service' => 'WFS',
      'version' => '1.1.0',
      'request' => 'GetFeature',
      'outputFormat' => 'application/json',
      'typeName' => 'avoindata:Osoiteluettelo_piste_rekisteritiedot',
      'propertyName' => 'kaupunginosa_tunnus,katuosoite',
      'CQL_FILTER' => "katuosoite = 'O''Brienin katu 1'",
    ], $query);
  }

  /**
   * Errors throw without the URL or the filter in the message.
   */
  #[DataProvider('errorProvider')]
  public function testError(Response|ConnectException $response, string $message): void {
    $this->expectException(WfsException::class);
    $this->expectExceptionMessageMatches('/^' . preg_quote($message, '/') . '$/');
    $this->createClient($response)->getFeatures('Layer', self::FILTER, ['sijaintialue']);
  }

  /**
   * Data provider for testError().
   *
   * @return array<string, array{\GuzzleHttp\Psr7\Response|\GuzzleHttp\Exception\ConnectException, string}>
   *   The response and the expected message.
   */
  public static function errorProvider(): array {
    $request = new Request('GET', KarttaWfsClient::BASE_URL . '?CQL_FILTER=' . rawurlencode(self::FILTER));
    $connectException = new ConnectException('cURL error 28 for ' . $request->getUri(), $request);
    $invalid = 'Invalid WFS response from Layer';

    return [
      'http' => [new Response(503), 'WFS request to Layer failed: HTTP 503'],
      'connection' => [$connectException, 'WFS request to Layer failed: ConnectException'],
      'XML exception report' => [new Response(200, [], '<ows:ExceptionReport version="1.0.0"/>'), $invalid],
      'no features' => [new Response(200, [], '{"type":"FeatureCollection"}'), $invalid],
    ];
  }

}
