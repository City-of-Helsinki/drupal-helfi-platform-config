<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\helfi_ai\District\DistrictResolver;
use Drupal\helfi_ai\District\Districts;
use Drupal\helfi_ai\District\KarttaWfsClient;
use Drupal\helfi_ai\District\NameRegister;
use Drupal\helfi_ai\District\WfsException;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Tests the district resolver.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictResolver::class)]
#[UsesClass(Districts::class)]
#[UsesClass(KarttaWfsClient::class)]
#[UsesClass(NameRegister::class)]
class DistrictResolverTest extends UnitTestCase {

  /**
   * WFS rows by layer and CQL filter; other requests fail.
   *
   * @var array<string, array<string, list<array<string, mixed>>>>
   */
  private array $features = [];

  /**
   * Name register entries by name: [districts, is area].
   *
   * @var array<string, array{list<int>, bool}>
   */
  private array $names = [];

  /**
   * The resolver under test.
   */
  private DistrictResolver $resolver;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $wfs = $this->createMock(KarttaWfsClient::class);
    $wfs->method('getFeatures')->willReturnCallback(fn (string $layer, string $filter): array =>
      $this->features[$layer][$filter] ?? throw new WfsException("Unexpected request to $layer: $filter"));
    $names = $this->createMock(NameRegister::class);
    $names->method('lookup')->willReturnCallback(fn (string $name): ?array => $this->names[$name] ?? NULL);

    $this->resolver = new DistrictResolver($wfs, $names);
  }

  /**
   * Creates a mention.
   *
   * @return array{base_form: string, type: string, number: string|null}
   *   The mention.
   */
  private static function mention(string $type, string $value, ?string $number = NULL): array {
    return ['base_form' => $value, 'type' => $type, 'number' => $number];
  }

  /**
   * Creates a mention of a number type.
   *
   * @return array{base_form: string, type: string, number: string|null}
   *   The mention.
   */
  private static function number(string $type, string $value): array {
    return self::mention($type, $value, $value);
  }

  /**
   * Mentions resolve to the district with the most votes.
   *
   * @param list<array{base_form: string, type: string, number: string|null}> $mentions
   *   The mentions.
   * @param int|null $expected
   *   The expected district.
   * @param array<string, array{list<int>, bool}> $names
   *   The name register entries.
   * @param array<string, array<string, list<array<string, mixed>>>> $features
   *   The WFS rows; every request must be listed.
   */
  #[DataProvider('resolveProvider')]
  public function testResolve(array $mentions, ?int $expected, array $names = [], array $features = []): void {
    $this->names = $names;
    $this->features = $features;

    $this->assertSame($expected, $this->resolver->resolve($mentions));
  }

  /**
   * Data provider for testResolve().
   *
   * @return array<string, array<mixed>>
   *   The mentions, the expected district, the names and the WFS rows.
   */
  public static function resolveProvider(): array {
    $block = fn (string $id, string $district) => ['Helsingin_korttelit' => ["korttelitunnus = '$id'" => [['sijaintialue' => $district]]]];
    $plans = [
      'Kaavahakemisto_alue_kaava_voimassa' => [
        "kaavatunnus = '12345'" => [['sijaintialue' => '047,048']],
        "kaavatunnus = '23456'" => [['sijaintialue' => '049']],
      ],
      'Kaavahakemisto_alue_kaava_vireilla' => [
        "kaavatunnus = '12345'" => [],
        "kaavatunnus = '23456'" => [['sijaintialue' => '048'], ['sijaintialue' => 'Ei tiedossa']],
      ],
    ];
    $addresses = fn (string $address, array $rows) => ['Osoiteluettelo_piste_rekisteritiedot' => ["katuosoite = '$address' OR adress = '$address'" => $rows]];
    $kotikatu = ['Kotikatu' => [[11], FALSE]];
    $kotikatuTwice = [self::mention('street', 'Kotikatu'), self::mention('street', 'Kotikatu')];
    $district = fn (string $value) => self::number('district_number', $value);
    $streets = [
      'Mannerheimintie' => [[2, 4, 13, 14, 15, 29], FALSE],
      'Nelikatu' => [[11, 12, 22, 23], FALSE],
      'Kolmikatu' => [[11, 12, 22], FALSE],
    ];

    return [
      'no mentions' => [[], NULL],
      'district number' => [[$district('047')], 47],
      'two district numbers' => [[self::number('district_number', '1 ja 2')], NULL],
      'property id' => [[self::number('property_id', 'Kiinteistö 091-049-0012-0003')], 49],
      'property id with unicode dashes' => [[self::number('property_id', "91\u{2212}47\u{2011}201\u{2013}1")], 47],
      'property id without dashes' => [[self::number('property_id', '09104702010001')], 47],
      'other municipality' => [[self::number('property_id', '092-047-0201-0001')], NULL],
      'other municipality without dashes' => [[self::number('property_id', '09204702010001')], NULL],
      'malformed property id' => [[self::number('property_id', '91472011')], NULL],
      'block' => [[self::number('block', 'kortteli 47201')], 47, [], $block('0910470201', '047')],
      'short block' => [[self::number('block', '2005')], 2, [], $block('0910020005', '002')],
      'too short block' => [[self::number('block', '201')], NULL],
      'too long block' => [[self::number('block', '470201')], NULL],
      'malformed plan' => [[self::number('plan_number', 'uusi')], NULL],
      'plans in force and in progress split their votes' => [
        [self::mention('plan_number', 'asemakaava 12345', '12 345'), self::number('plan_number', '23456')],
        48,
        [],
        $plans,
      ],
      'a whole vote beats split votes' => [
        [self::number('plan_number', '12345'), $district('49')],
        49,
        [],
        $plans,
      ],
      'address with a normalized number is specific' => [
        [...$kotikatuTwice, self::mention('address', 'Mannerheimintie', '15 B')],
        13,
        $kotikatu,
        $addresses('Mannerheimintie 15b', [['kaupunginosa_tunnus' => 13]]),
      ],
      'unknown address and address without a number count as streets' => [
        [self::mention('address', 'Kotikatu', "11 \u{2013} 13"), self::mention('address', 'Kotikatu'), $district('12')],
        12,
        $kotikatu,
        $addresses('Kotikatu 11-13', []),
      ],
      'official district name wins over the register' => [
        [self::mention('district_name', 'bortre tölö')],
        14,
        ['bortre tölö' => [[55, 56, 57, 58, 59], TRUE]],
      ],
      'register name extracted as a district name beats streets' => [
        [...$kotikatuTwice, self::mention('district_name', 'Kontula')],
        47,
        $kotikatu + ['Kontula' => [[47], FALSE]],
      ],
      'register area beats streets' => [
        [...$kotikatuTwice, self::mention('named_place', 'Kontula')],
        47,
        $kotikatu + ['Kontula' => [[47], TRUE]],
      ],
      'named place counts as a street' => [
        [...$kotikatuTwice, self::mention('named_place', 'Kontula')],
        11,
        $kotikatu + ['Kontula' => [[47], FALSE]],
      ],
      'streets in more than three districts never vote' => [
        [self::mention('street', 'Mannerheimintie'), self::mention('street', 'Nelikatu')],
        NULL,
        $streets,
      ],
      'a street in three districts votes' => [
        [self::mention('street', 'Mannerheimintie'), self::mention('street', 'Kolmikatu')],
        11,
        $streets,
      ],
      'a tie goes to the most votes overall' => [
        [$district('47'), $district('49'), self::mention('street', 'Kotikatu')],
        49,
        ['Kotikatu' => [[49], FALSE]],
      ],
      'then to the first mentioned' => [
        [self::mention('street', 'Kotikatu'), self::mention('street', 'Toinenkatu'), $district('49'), $district('47')],
        47,
        ['Kotikatu' => [[47], FALSE], 'Toinenkatu' => [[49], FALSE]],
      ],
    ];
  }

  /**
   * Register errors are thrown.
   */
  public function testWfsError(): void {
    $this->expectException(WfsException::class);
    $this->resolver->resolve([self::number('block', '12345')]);
  }

}
