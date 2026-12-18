<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads the City of Helsinki open geodata registers on kartta.hel.fi.
 *
 * The registers are public and need no key.
 */
class KarttaWfsClient {

  /**
   * The WFS endpoint.
   */
  public const string BASE_URL = 'https://kartta.hel.fi/ws/geoserver/avoindata/wfs';

  public function __construct(
    #[Autowire(service: 'helfi_ai.kartta_http_client')] private readonly ClientInterface $httpClient,
  ) {
  }

  /**
   * Gets the properties of the features matching a filter.
   *
   * Geometries are not requested, which keeps the responses small.
   *
   * @param string $layer
   *   The layer name without the 'avoindata:' prefix.
   * @param string $cqlFilter
   *   A CQL filter; values must be quoted with self::quote().
   * @param list<string> $properties
   *   The properties to return.
   *
   * @return list<array<string, mixed>>
   *   The properties of each matching feature.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  public function getFeatures(string $layer, string $cqlFilter, array $properties): array {
    $query = [
      'service' => 'WFS',
      'version' => '1.1.0',
      'request' => 'GetFeature',
      'outputFormat' => 'application/json',
      'typeName' => 'avoindata:' . $layer,
      'propertyName' => implode(',', $properties),
      'CQL_FILTER' => $cqlFilter,
    ];

    try {
      $response = $this->httpClient->request('GET', self::BASE_URL, ['query' => $query]);
    }
    catch (GuzzleException $e) {
      // The message of a Guzzle error contains the URL, and the filter in it
      // contains place names from the document.
      $status = $e instanceof RequestException ? $e->getResponse()?->getStatusCode() : NULL;
      $reason = $status ? 'HTTP ' . $status : (new \ReflectionClass($e))->getShortName();
      throw new WfsException(sprintf('WFS request to %s failed: %s', $layer, $reason), previous: $e);
    }

    // An invalid filter gives HTTP 200 with an XML exception report.
    $data = json_decode((string) $response->getBody(), TRUE);
    if (!is_array($data) || !is_array($data['features'] ?? NULL)) {
      throw new WfsException(sprintf('Invalid WFS response from %s', $layer));
    }

    $rows = [];
    foreach ($data['features'] as $feature) {
      if (is_array($feature) && is_array($feature['properties'] ?? NULL)) {
        $rows[] = $feature['properties'];
      }
    }
    return $rows;
  }

  /**
   * Quotes a value for a CQL filter.
   *
   * @param string $value
   *   The value.
   *
   * @return string
   *   The quoted value.
   */
  public static function quote(string $value): string {
    return "'" . str_replace("'", "''", $value) . "'";
  }

}
