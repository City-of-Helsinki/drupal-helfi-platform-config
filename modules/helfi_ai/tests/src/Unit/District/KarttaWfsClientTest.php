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
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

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
   * Creates a client that returns the given responses.
   *
   * @param array<\Psr\Http\Message\ResponseInterface|\GuzzleHttp\Exception\GuzzleException> $responses
   *   The responses.
   *
   * @return \Drupal\helfi_ai\District\KarttaWfsClient
   *   The client.
   */
  private function createClient(array $responses): KarttaWfsClient {
    return new KarttaWfsClient($this->createMockHistoryMiddlewareHttpClient($this->history, $responses));
  }

  /**
   * Gets the query parameters of a sent request.
   *
   * @param int $index
   *   The request index.
   *
   * @return array<mixed>
   *   The query parameters.
   */
  private function sentQuery(int $index = 0): array {
    parse_str($this->history[$index]['request']->getUri()->getQuery(), $query);
    return $query;
  }

  /**
   * A filtered request asks for the layer, properties and filter as JSON.
   */
  public function testGetFeaturesWithFilter(): void {
    $body = json_encode([
      'type' => 'FeatureCollection',
      'features' => [
        ['type' => 'Feature', 'properties' => ['kaupunginosa_tunnus' => '047']],
        ['type' => 'Feature', 'geometry' => NULL],
        'not a feature',
        ['type' => 'Feature', 'properties' => ['kaupunginosa_tunnus' => 48]],
      ],
    ]);
    $client = $this->createClient([new Response(200, [], (string) $body)]);

    $properties = ['kaupunginosa_tunnus', 'katuosoite'];
    $rows = $client->getFeatures('Osoiteluettelo_piste_rekisteritiedot', self::FILTER, $properties);

    // Features without properties are skipped.
    $this->assertSame([
      ['kaupunginosa_tunnus' => '047'],
      ['kaupunginosa_tunnus' => 48],
    ], $rows);

    $request = $this->history[0]['request'];
    $this->assertSame('GET', $request->getMethod());
    $this->assertSame(KarttaWfsClient::BASE_URL, (string) $request->getUri()->withQuery(''));
    $this->assertSame([
      'service' => 'WFS',
      'version' => '1.1.0',
      'request' => 'GetFeature',
      'outputFormat' => 'application/json',
      'typeName' => 'avoindata:Osoiteluettelo_piste_rekisteritiedot',
      'propertyName' => 'kaupunginosa_tunnus,katuosoite',
      'CQL_FILTER' => self::FILTER,
    ], $this->sentQuery());
  }

  /**
   * Values are quoted with single quotes doubled.
   */
  #[TestWith(['Kallio', "'Kallio'"])]
  #[TestWith(["O'Brienin katu 1", "'O''Brienin katu 1'"])]
  #[TestWith(["''", "''''''"])]
  #[TestWith(['', "''"])]
  public function testQuote(string $value, string $expected): void {
    $this->assertSame($expected, KarttaWfsClient::quote($value));
  }

  /**
   * A response that is not a JSON feature collection throws.
   */
  #[TestWith(['xml'])]
  #[TestWith(['{not json'])]
  #[TestWith(['"a string"'])]
  #[TestWith(['{"type":"FeatureCollection"}'])]
  #[TestWith(['{"features":"none"}'])]
  public function testInvalidResponse(string $body): void {
    if ($body === 'xml') {
      // An invalid filter gives HTTP 200 with an XML exception report.
      $body = (string) file_get_contents(__DIR__ . '/../../../fixtures/district/wfs-exception.xml');
    }
    $client = $this->createClient([new Response(200, ['Content-Type' => 'text/xml'], $body)]);

    $this->expectException(WfsException::class);
    $this->expectExceptionMessage('Invalid WFS response from Kaavahakemisto_alue_kaava_voimassa');
    $client->getFeatures('Kaavahakemisto_alue_kaava_voimassa', self::FILTER, ['sijaintialue']);
  }

  /**
   * An HTTP error throws without the URL or the filter in the message.
   */
  #[TestWith([503])]
  #[TestWith([404])]
  public function testHttpError(int $status): void {
    $client = $this->createClient([new Response($status, [], 'Service Unavailable')]);

    $e = $this->catchWfsException($client);

    $this->assertSame("WFS request to Osoiteluettelo_piste_rekisteritiedot failed: HTTP $status", $e->getMessage());
    $this->assertNotNull($e->getPrevious());
    $this->assertMessageIsPrivate($e);
  }

  /**
   * A connection error throws without the URL or the filter in the message.
   */
  public function testConnectionError(): void {
    $request = new Request('GET', KarttaWfsClient::BASE_URL . '?CQL_FILTER=' . rawurlencode(self::FILTER));
    $previous = new ConnectException('cURL error 28 for ' . $request->getUri(), $request);
    $client = $this->createClient([$previous]);

    $e = $this->catchWfsException($client);

    $this->assertSame('WFS request to Osoiteluettelo_piste_rekisteritiedot failed: ConnectException', $e->getMessage());
    $this->assertSame($previous, $e->getPrevious());
    $this->assertMessageIsPrivate($e);
  }

  /**
   * Calls the client and returns the thrown WFS exception.
   *
   * @param \Drupal\helfi_ai\District\KarttaWfsClient $client
   *   The client.
   *
   * @return \Drupal\helfi_ai\District\WfsException
   *   The exception.
   */
  private function catchWfsException(KarttaWfsClient $client): WfsException {
    try {
      $client->getFeatures('Osoiteluettelo_piste_rekisteritiedot', self::FILTER, ['kaupunginosa_tunnus']);
    }
    catch (WfsException $e) {
      return $e;
    }
    $this->fail('No WfsException was thrown.');
  }

  /**
   * Asserts that an exception message has neither the URL nor the filter.
   *
   * @param \Drupal\helfi_ai\District\WfsException $e
   *   The exception.
   */
  private function assertMessageIsPrivate(WfsException $e): void {
    $this->assertStringNotContainsString('kartta.hel.fi', $e->getMessage());
    $this->assertStringNotContainsString('Salainen', $e->getMessage());
    $this->assertStringNotContainsString('CQL_FILTER', $e->getMessage());
  }

}
