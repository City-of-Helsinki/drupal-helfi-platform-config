<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Resolves place mentions to Helsinki kaupunginosat.
 *
 * Uses only the city's open geodata registers; no language model decides a
 * district. Only mentions the content is about (role 'subject') are used.
 *
 * The result is one district: the one the content is most about. Each
 * mention has one vote, split between the districts it lies in. Specific
 * mentions (district names and numbers, properties, blocks, plans, addresses,
 * area names) decide; streets and named places decide only when there is no
 * specific mention, and a street crossing more than
 * self::MAX_STREET_DISTRICTS districts never counts. Ties go to the district
 * with more votes from all mentions, then to the one mentioned first.
 */
class DistrictResolver {

  /**
   * The most districts a non-specific mention may span and still count.
   */
  public const int MAX_STREET_DISTRICTS = 3;

  /**
   * How long found register values are cached, in seconds.
   */
  private const int CACHE_TTL = 604800;

  /**
   * How long missing or changing register values are cached, in seconds.
   */
  private const int CACHE_TTL_SHORT = 86400;

  public function __construct(
    private readonly KarttaWfsClient $wfs,
    private readonly NameRegister $names,
    #[Autowire(service: 'cache.default')] private readonly CacheBackendInterface $cache,
    private readonly TimeInterface $time,
  ) {
  }

  /**
   * Resolves place mentions to districts.
   *
   * @param list<\Drupal\helfi_ai\District\PlaceMention> $mentions
   *   The mentions.
   *
   * @return \Drupal\helfi_ai\District\ResolvedDistricts
   *   The districts and the evidence for each subject mention.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   *   When a register cannot be read.
   */
  public function resolve(array $mentions): ResolvedDistricts {
    $evidence = $specific = $all = $first = [];

    foreach ($mentions as $mention) {
      if ($mention->role !== MentionRole::Subject) {
        continue;
      }
      [$districts, $isSpecific, $source] = $this->resolveMention($mention);
      $evidence[] = new Evidence($mention->text, $mention->type->value, $districts, $source);

      if (!$districts || (!$isSpecific && count($districts) > self::MAX_STREET_DISTRICTS)) {
        continue;
      }
      $vote = 1 / count($districts);
      foreach ($districts as $district) {
        $all[$district] = ($all[$district] ?? 0) + $vote;
        $first[$district] ??= count($first);
        if ($isSpecific) {
          $specific[$district] = ($specific[$district] ?? 0) + $vote;
        }
      }
    }

    return new ResolvedDistricts(self::elect($specific ?: $all, $all, $first), $evidence);
  }

  /**
   * Picks the district with the most deciding votes, then most votes overall.
   *
   * @param array<int, float> $votes
   *   The deciding votes by district: those of specific mentions, or of all
   *   mentions when there is no specific one.
   * @param array<int, float> $allVotes
   *   The votes of all counted mentions, for breaking ties.
   * @param array<int, int> $order
   *   The order in which the districts were first mentioned, for breaking
   *   the remaining ties.
   *
   * @return list<int>
   *   The winning district, or an empty list when there are no votes.
   */
  private static function elect(array $votes, array $allVotes, array $order): array {
    if (!$votes) {
      return [];
    }
    $districts = array_keys($votes);
    usort($districts, fn (int $a, int $b) =>
      [$votes[$b], $allVotes[$b], $order[$a]] <=> [$votes[$a], $allVotes[$a], $order[$b]]);

    return [$districts[0]];
  }

  /**
   * Resolves one mention.
   *
   * @param \Drupal\helfi_ai\District\PlaceMention $mention
   *   The mention.
   *
   * @return array{list<int>, bool, string|null}
   *   The districts, whether the mention is specific, and the register used.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function resolveMention(PlaceMention $mention): array {
    $value = $mention->number ?? $mention->baseForm;

    return match ($mention->type) {
      MentionType::DistrictNumber => [$this->districtNumber($value), TRUE, NULL],
      MentionType::PropertyId => [$this->propertyId($value), TRUE, NULL],
      MentionType::Block => [$this->block($value), TRUE, 'Helsingin_korttelit'],
      MentionType::PlanNumber => [$this->plan($value), TRUE, 'Kaavahakemisto'],
      MentionType::Address => $this->address($mention),
      default => $this->name($mention->baseForm, $mention->type === MentionType::DistrictName),
    };
  }

  /**
   * Resolves a district number.
   *
   * A value with several numbers, such as "1 ja 2", resolves to nothing.
   *
   * @param string $value
   *   The number as written.
   *
   * @return list<int>
   *   The district, or an empty list.
   */
  private function districtNumber(string $value): array {
    preg_match_all('/\d+/', $value, $matches);
    $number = count($matches[0]) === 1 ? Districts::normalize($matches[0][0]) : NULL;

    return $number ? [$number] : [];
  }

  /**
   * Resolves a property id (kiinteistötunnus).
   *
   * The district is a part of the id: 91-KK-RRR-YY, 091-KKK-RRRR-YYYY or the
   * same as 14 digits. Ids of other municipalities and register villages
   * (4xx) are skipped: the latter's district can only be found from the
   * property's location.
   *
   * @param string $value
   *   The id as written.
   *
   * @return list<int>
   *   The district, or an empty list.
   */
  private function propertyId(string $value): array {
    $value = (string) preg_replace('/[^\d-]/', '', self::normalizeDashes($value));
    $parts = explode('-', $value);

    // 91 / 091 is the municipality code of Helsinki.
    $district = match (TRUE) {
      count($parts) > 1 => in_array($parts[0], ['91', '091'], TRUE) ? $parts[1] : '',
      strlen($value) === 14 && str_starts_with($value, '091') => substr($value, 3, 3),
      default => '',
    };
    $number = $district !== '' ? Districts::normalize($district) : NULL;

    return $number ? [$number] : [];
  }

  /**
   * Resolves a block (kortteli) number such as 47201 (district 47, block 201).
   *
   * @param string $value
   *   The block number as written.
   *
   * @return list<int>
   *   The districts, or an empty list.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function block(string $value): array {
    $digits = (string) preg_replace('/\D/', '', $value);
    if (strlen($digits) < 4 || strlen($digits) > 5) {
      return [];
    }
    $id = '091' . str_pad(substr($digits, 0, -3), 3, '0', STR_PAD_LEFT) . str_pad(substr($digits, -3), 4, '0', STR_PAD_LEFT);

    return $this->lookup('Helsingin_korttelit', 'korttelitunnus', $id, 'sijaintialue', self::CACHE_TTL);
  }

  /**
   * Resolves a detailed plan (asemakaava) number, in force or in progress.
   *
   * @param string $value
   *   The plan number as written.
   *
   * @return list<int>
   *   The districts, or an empty list.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function plan(string $value): array {
    $digits = (string) preg_replace('/\D/', '', $value);
    if ($digits === '') {
      return [];
    }
    $districts = array_unique([
      ...$this->lookup('Kaavahakemisto_alue_kaava_voimassa', 'kaavatunnus', $digits, 'sijaintialue', self::CACHE_TTL),
      ...$this->lookup('Kaavahakemisto_alue_kaava_vireilla', 'kaavatunnus', $digits, 'sijaintialue', self::CACHE_TTL_SHORT),
    ]);
    sort($districts);

    return $districts;
  }

  /**
   * Resolves a street address, in Finnish or Swedish.
   *
   * An address range such as "11-13" falls back to its first number, and an
   * address that is not in the register counts as a bare street.
   *
   * @param \Drupal\helfi_ai\District\PlaceMention $mention
   *   The mention.
   *
   * @return array{list<int>, bool, string|null}
   *   The districts, whether the result is specific, and the register used.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function address(PlaceMention $mention): array {
    $number = $mention->number !== NULL ? self::normalizeHouseNumber($mention->number) : '';
    $candidates = [trim($mention->baseForm . ' ' . $number)];

    if (preg_match('/^(\d+)\s*-/u', $number, $matches) === 1) {
      $candidates[] = trim($mention->baseForm . ' ' . $matches[1]);
    }

    foreach ($number !== '' ? $candidates : [] as $address) {
      $address = (string) preg_replace('/\s+/u', ' ', $address);
      $districts = $this->lookup(
        'Osoiteluettelo_piste_rekisteritiedot',
        ['katuosoite', 'adress'],
        $address,
        'kaupunginosa_tunnus',
        self::CACHE_TTL,
      );
      if ($districts) {
        return [$districts, TRUE, 'Osoiteluettelo_piste_rekisteritiedot'];
      }
    }
    return $this->name($mention->baseForm, FALSE);
  }

  /**
   * Resolves a name from the name register.
   *
   * @param string $name
   *   The name.
   * @param bool $isDistrictName
   *   Whether the mention was extracted as a district name.
   *
   * @return array{list<int>, bool, string|null}
   *   The districts, whether the result is specific, and the register used.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function name(string $name, bool $isDistrictName): array {
    // An official district name is exact; the register also has larger areas
    // with the same name, such as the Östersundom peruspiiri (55–59).
    if ($number = Districts::numberFromName($name)) {
      return [[$number], TRUE, NULL];
    }
    $entry = $this->names->lookup($name);

    if (!$entry) {
      return [[], $isDistrictName, NameRegister::LAYER];
    }
    return [$entry->districts, $isDistrictName || $entry->specific, NameRegister::LAYER];
  }

  /**
   * Normalizes a house number to the register format, e.g. "1 A" → "1a".
   *
   * @param string $number
   *   The house number.
   *
   * @return string
   *   The normalized number.
   */
  private static function normalizeHouseNumber(string $number): string {
    $number = self::normalizeDashes(trim($number));
    $number = (string) preg_replace('/\s*-\s*/u', '-', $number);

    return (string) preg_replace_callback('/(\d)\s*(\p{L})\b/u', fn (array $m) => $m[1] . mb_strtolower($m[2]), $number);
  }

  /**
   * Replaces dash and minus characters with a hyphen-minus.
   *
   * @param string $value
   *   The value.
   *
   * @return string
   *   The value with ASCII hyphens only.
   */
  private static function normalizeDashes(string $value): string {
    return (string) preg_replace('/[\p{Pd}\x{2212}]/u', '-', $value);
  }

  /**
   * Looks up the districts of a register value, with caching.
   *
   * @param string $layer
   *   The WFS layer.
   * @param string|list<string> $fields
   *   The field, or fields any of which may match.
   * @param string $value
   *   The value to match.
   * @param string $districtField
   *   The field holding the district number.
   * @param int $ttl
   *   How long a found value is cached; a missing one is cached for a day.
   *
   * @return list<int>
   *   The districts, sorted.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function lookup(string $layer, string|array $fields, string $value, string $districtField, int $ttl): array {
    $cid = sprintf('helfi_ai:district:%s:%s', $layer, hash('sha256', $value));

    if ($cached = $this->cache->get($cid)) {
      return $cached->data;
    }
    $filter = implode(' OR ', array_map(
      fn (string $field) => sprintf('%s = %s', $field, KarttaWfsClient::quote($value)),
      (array) $fields,
    ));

    $districts = [];
    foreach ($this->wfs->getFeatures($layer, $filter, [$districtField]) as $row) {
      $raw = $row[$districtField] ?? NULL;
      // A plan may span districts: "047" or "047,048".
      $parts = match (TRUE) {
        is_int($raw) => [$raw],
        is_string($raw) => preg_split('/\D+/', $raw, flags: PREG_SPLIT_NO_EMPTY),
        default => [],
      };

      foreach ($parts ?: [] as $part) {
        if ($number = Districts::normalize($part)) {
          $districts[] = $number;
        }
      }
    }
    $districts = array_values(array_unique($districts));
    sort($districts);

    $this->cache->set($cid, $districts, $this->time->getCurrentTime() + ($districts ? $ttl : min($ttl, self::CACHE_TTL_SHORT)));

    return $districts;
  }

}
