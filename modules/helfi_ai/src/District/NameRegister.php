<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Looks up names in the city's name register (nimistö).
 *
 * The register is small (about 7 000 names in force), so it is loaded whole
 * and cached instead of querying it name by name.
 */
class NameRegister {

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
  ) {
  }

  /**
   * Looks up a Finnish or Swedish name.
   *
   * @param string $name
   *   The name.
   *
   * @return array{list<int>, bool}|null
   *   The districts of the name and whether it is an area, or NULL when the
   *   name is not in the register or lies in no district.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  public function lookup(string $name): ?array {
    return $this->getIndex()[self::normalizeName($name)] ?? NULL;
  }

  /**
   * Normalizes a name for lookups: lower case, no spaces or dashes.
   *
   * @param string $name
   *   The name.
   *
   * @return string
   *   The normalized name.
   */
  public static function normalizeName(string $name): string {
    return mb_strtolower((string) preg_replace('/[\s\-‐‑–—]+/u', '', $name));
  }

  /**
   * Gets the name index, from the cache or the register.
   *
   * @return array<string, array{list<int>, bool}>
   *   Districts and the area flag, keyed by normalized name.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function getIndex(): array {
    if ($this->index !== NULL) {
      return $this->index;
    }
    if ($cached = $this->cache->get(self::CACHE_ID)) {
      return $this->index = $cached->data;
    }
    $rows = $this->wfs->getFeatures(
      'Nimisto_piste_rekisteritiedot',
      "olotila_selite = 'Voimassa oleva'",
      ['nimi_suomi', 'nimi_ruotsi', 'laji_selite', 'nimikategoria'],
    );
    if (!$rows) {
      throw new WfsException('The name register is empty');
    }

    $this->index = $this->buildIndex($rows);
    $this->cache->set(self::CACHE_ID, $this->index, $this->time->getCurrentTime() + self::CACHE_TTL);

    return $this->index;
  }

  /**
   * Builds the name index from the register rows.
   *
   * @param list<array<string, mixed>> $rows
   *   The register rows.
   *
   * @return array<string, array{list<int>, bool}>
   *   Districts and the area flag, keyed by normalized name.
   */
  private function buildIndex(array $rows): array {
    $index = [];
    foreach ($rows as $row) {
      // A category such as "11 KALLIO, 12 ALPPI".
      $category = is_string($row['nimikategoria'] ?? NULL) ? $row['nimikategoria'] : '';
      preg_match_all('/(?:^|,\s*)(\d{1,2})\s+\p{Lu}/u', $category, $matches);
      $districts = array_filter(array_map(Districts::normalize(...), $matches[1]));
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
