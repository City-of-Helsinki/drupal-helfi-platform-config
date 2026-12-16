<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Looks up names in the city's name register (nimistö).
 *
 * The register has about 7 000 names in force (streets, parks, districts,
 * …), so the whole register is loaded once and kept in the cache, instead of
 * querying it name by name. Lookups ignore case, spaces and dashes and match
 * both Finnish and Swedish names.
 */
class NameRegister {

  /**
   * The WFS layer.
   */
  public const string LAYER = 'Nimisto_piste_rekisteritiedot';

  /**
   * The cache id of the name index.
   */
  private const string CACHE_ID = 'helfi_ai:district:names:v1';

  /**
   * How long the name index is kept, in seconds.
   */
  private const int CACHE_TTL = 604800;

  /**
   * Name types that are areas rather than streets or places.
   */
  private const string AREA_TYPES = '/kaupunginosa|osa-alue|suunnittelualue|peruspiiri/iu';

  /**
   * The name index, loaded once per process.
   *
   * @var array<string, array{list<int>, bool}>|null
   */
  private ?array $index = NULL;

  public function __construct(
    private readonly KarttaWfsClient $wfs,
    #[Autowire(service: 'cache.default')] private readonly CacheBackendInterface $cache,
    private readonly TimeInterface $time,
    #[Autowire(service: 'logger.channel.helfi_ai')] private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * Looks up a name.
   *
   * @param string $name
   *   The name, in Finnish or Swedish.
   *
   * @return \Drupal\helfi_ai\District\NameEntry|null
   *   The districts of the name, or NULL when the name is not in the register
   *   or lies in no district.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  public function lookup(string $name): ?NameEntry {
    $entry = $this->getIndex()[self::normalizeName($name)] ?? NULL;

    return $entry ? new NameEntry($entry[0], $entry[1]) : NULL;
  }

  /**
   * Normalizes a name for lookups.
   *
   * @param string $name
   *   The name.
   *
   * @return string
   *   The name in lower case without spaces and dashes.
   */
  public static function normalizeName(string $name): string {
    return mb_strtolower((string) preg_replace('/[\s\-‐‑–—]+/u', '', $name));
  }

  /**
   * Gets the district numbers from a name category.
   *
   * @param string $category
   *   The category, e.g. "11 KALLIO, 12 ALPPIHARJU, Hämeen paikannimet".
   *
   * @return list<int>
   *   The district numbers.
   */
  public static function districtsFromCategory(string $category): array {
    preg_match_all('/(?:^|,\s*)(\d{1,2})\s+\p{Lu}/u', $category, $matches);

    $districts = [];
    foreach ($matches[1] as $number) {
      if (Districts::isValid((int) $number)) {
        $districts[] = (int) $number;
      }
    }
    return $districts;
  }

  /**
   * Gets the name index, from the cache or the register.
   *
   * @return array<string, array{list<int>, bool}>
   *   District numbers and the area flag, keyed by normalized name.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function getIndex(): array {
    if ($this->index !== NULL) {
      return $this->index;
    }
    $cached = $this->cache->get(self::CACHE_ID, TRUE);

    if ($cached && $cached->valid) {
      return $this->index = $cached->data;
    }

    try {
      $index = $this->buildIndex();
    }
    catch (WfsException $e) {
      // Names change rarely, so an expired index is better than none.
      if (!$cached) {
        throw $e;
      }
      $this->logger->warning('Using an expired name register: @message', ['@message' => $e->getMessage()]);
      return $this->index = $cached->data;
    }
    $this->cache->set(self::CACHE_ID, $index, $this->time->getCurrentTime() + self::CACHE_TTL);

    return $this->index = $index;
  }

  /**
   * Builds the name index from the register.
   *
   * @return array<string, array{list<int>, bool}>
   *   District numbers and the area flag, keyed by normalized name.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function buildIndex(): array {
    $rows = $this->wfs->getFeatures(
      self::LAYER,
      "olotila_selite = 'Voimassa oleva'",
      ['nimi_suomi', 'nimi_ruotsi', 'laji_selite', 'nimikategoria'],
    );
    if (!$rows) {
      throw new WfsException('The name register is empty');
    }

    $index = [];
    foreach ($rows as $row) {
      $districts = self::districtsFromCategory(is_string($row['nimikategoria'] ?? NULL) ? $row['nimikategoria'] : '');
      if (!$districts) {
        continue;
      }
      $area = is_string($row['laji_selite'] ?? NULL) && preg_match(self::AREA_TYPES, $row['laji_selite']) === 1;

      foreach (['nimi_suomi', 'nimi_ruotsi'] as $field) {
        if (!is_string($row[$field] ?? NULL) || trim($row[$field]) === '') {
          continue;
        }
        $key = self::normalizeName($row[$field]);
        [$known, $knownArea] = $index[$key] ?? [[], FALSE];
        $merged = array_values(array_unique([...$known, ...$districts]));
        sort($merged);
        $index[$key] = [$merged, $knownArea || $area];
      }
    }
    return $index;
  }

}
