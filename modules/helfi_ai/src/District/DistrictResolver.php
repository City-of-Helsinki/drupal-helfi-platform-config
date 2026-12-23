<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

/**
 * Elects one district from place mentions with the city registers.
 *
 * Each mention has one vote, split between its districts. Streets and named
 * places count only when there is no more specific mention, and only when
 * they span at most self::MAX_STREET_DISTRICTS districts.
 */
class DistrictResolver {

  /**
   * The most districts a non-specific mention may span and still count.
   */
  private const int MAX_STREET_DISTRICTS = 3;

  public function __construct(
    private readonly KarttaWfsClient $wfs,
    private readonly NameRegister $names,
  ) {
  }

  /**
   * Resolves place mentions to the district the content is most about.
   *
   * @param list<array{base_form: string, type: string, number: string|null}> $mentions
   *   The mentions the content is about.
   *
   * @return int|null
   *   The district number, or NULL.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  public function resolve(array $mentions): ?int {
    $specific = $all = $first = [];

    foreach ($mentions as $mention) {
      [$districts, $isSpecific] = $this->resolveMention($mention);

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

    $votes = $specific ?: $all;
    if (!$votes) {
      return NULL;
    }
    // Ties go to the most votes from all mentions, then to the first one.
    $districts = array_keys($votes);
    usort($districts, fn (int $a, int $b) =>
      [$votes[$b], $all[$b], $first[$a]] <=> [$votes[$a], $all[$a], $first[$b]]);

    return $districts[0];
  }

  /**
   * Resolves one mention.
   *
   * @param array{base_form: string, type: string, number: string|null} $mention
   *   The mention.
   *
   * @return array{list<int>, bool}
   *   The districts and whether the mention is specific.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function resolveMention(array $mention): array {
    $value = $mention['number'] ?? $mention['base_form'];

    return match ($mention['type']) {
      'district_number' => [$this->districtNumber($value), TRUE],
      'property_id' => [$this->propertyId($value), TRUE],
      'block' => [$this->block($value), TRUE],
      'plan_number' => [$this->plan($value), TRUE],
      'address' => $this->address($mention['base_form'], $mention['number']),
      default => $this->name($mention['base_form'], $mention['type'] === 'district_name'),
    };
  }

  /**
   * Resolves a district number; "1 ja 2" resolves to nothing.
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
   * Resolves a Helsinki property id (91-KK-RRR-YY, 091-KKK-RRRR-YYYY).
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
    $number = Districts::normalize($district);

    return $number ? [$number] : [];
  }

  /**
   * Resolves a block number such as 47201 (district 47, block 201).
   *
   * @param string $value
   *   The block number as written.
   *
   * @return list<int>
   *   The districts.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function block(string $value): array {
    $digits = (string) preg_replace('/\D/', '', $value);
    if (strlen($digits) < 4 || strlen($digits) > 5) {
      return [];
    }
    $id = '091' . str_pad(substr($digits, 0, -3), 3, '0', STR_PAD_LEFT) . str_pad(substr($digits, -3), 4, '0', STR_PAD_LEFT);

    return $this->lookup('Helsingin_korttelit', 'korttelitunnus', $id, 'sijaintialue');
  }

  /**
   * Resolves a detailed plan number, in force or in progress.
   *
   * @param string $value
   *   The plan number as written.
   *
   * @return list<int>
   *   The districts.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function plan(string $value): array {
    $digits = (string) preg_replace('/\D/', '', $value);
    if ($digits === '') {
      return [];
    }
    $districts = array_unique([
      ...$this->lookup('Kaavahakemisto_alue_kaava_voimassa', 'kaavatunnus', $digits, 'sijaintialue'),
      ...$this->lookup('Kaavahakemisto_alue_kaava_vireilla', 'kaavatunnus', $digits, 'sijaintialue'),
    ]);
    sort($districts);

    return $districts;
  }

  /**
   * Resolves a street address; one not in the register counts as a street.
   *
   * @param string $street
   *   The street name.
   * @param string|null $number
   *   The house number.
   *
   * @return array{list<int>, bool}
   *   The districts and whether the result is specific.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function address(string $street, ?string $number): array {
    if ($number !== NULL && trim($number) !== '') {
      $address = (string) preg_replace('/\s+/u', ' ', trim($street . ' ' . self::normalizeHouseNumber($number)));
      if ($districts = $this->lookup('Osoiteluettelo_piste_rekisteritiedot', ['katuosoite', 'adress'], $address, 'kaupunginosa_tunnus')) {
        return [$districts, TRUE];
      }
    }
    return $this->name($street, FALSE);
  }

  /**
   * Resolves a name from the name register.
   *
   * @param string $name
   *   The name.
   * @param bool $isDistrictName
   *   Whether the mention was extracted as a district name.
   *
   * @return array{list<int>, bool}
   *   The districts and whether the result is specific.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function name(string $name, bool $isDistrictName): array {
    // An official district name is exact; the register also has larger areas
    // with the same name, such as the Östersundom peruspiiri (55–59).
    if ($number = Districts::numberFromName($name)) {
      return [[$number], TRUE];
    }
    [$districts, $area] = $this->names->lookup($name) ?? [[], FALSE];

    return [$districts, $isDistrictName || $area];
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
    $number = (string) preg_replace('/\s*-\s*/u', '-', self::normalizeDashes(trim($number)));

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
   * Looks up the districts of a register value.
   *
   * @param string $layer
   *   The WFS layer.
   * @param string|list<string> $fields
   *   The field, or fields any of which may match.
   * @param string $value
   *   The value to match.
   * @param string $districtField
   *   The field holding the district number.
   *
   * @return list<int>
   *   The districts, sorted.
   *
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  private function lookup(string $layer, string|array $fields, string $value, string $districtField): array {
    $filter = implode(' OR ', array_map(
      fn (string $field) => sprintf('%s = %s', $field, KarttaWfsClient::quote($value)),
      (array) $fields,
    ));

    $districts = [];
    foreach ($this->wfs->getFeatures($layer, $filter, [$districtField]) as $row) {
      $raw = $row[$districtField] ?? NULL;
      // A plan may span districts: "047" or "047,048".
      foreach (preg_split('/\D+/', is_scalar($raw) ? (string) $raw : '', flags: PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
        if ($number = Districts::normalize($part)) {
          $districts[] = $number;
        }
      }
    }
    $districts = array_values(array_unique($districts));
    sort($districts);

    return $districts;
  }

}
