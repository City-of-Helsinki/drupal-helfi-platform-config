<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\District;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\helfi_ai\District\DistrictResolver;
use Drupal\helfi_ai\District\Districts;
use Drupal\helfi_ai\District\Evidence;
use Drupal\helfi_ai\District\KarttaWfsClient;
use Drupal\helfi_ai\District\MentionRole;
use Drupal\helfi_ai\District\MentionType;
use Drupal\helfi_ai\District\NameEntry;
use Drupal\helfi_ai\District\NameRegister;
use Drupal\helfi_ai\District\PlaceMention;
use Drupal\helfi_ai\District\ResolvedDistricts;
use Drupal\helfi_ai\District\WfsException;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Tests the district resolver.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictResolver::class)]
#[UsesClass(Districts::class)]
#[UsesClass(Evidence::class)]
#[UsesClass(KarttaWfsClient::class)]
#[UsesClass(NameEntry::class)]
#[UsesClass(NameRegister::class)]
#[UsesClass(PlaceMention::class)]
#[UsesClass(ResolvedDistricts::class)]
class DistrictResolverTest extends UnitTestCase {

  /**
   * WFS rows by layer and CQL filter.
   *
   * @var array<string, array<string, list<array<string, mixed>>>>
   */
  private array $features = [];

  /**
   * The WFS requests made: [layer, filter, properties].
   *
   * @var list<array{string, string|null, list<string>}>
   */
  private array $requests = [];

  /**
   * Name register entries by name.
   *
   * @var array<string, \Drupal\helfi_ai\District\NameEntry>
   */
  private array $names = [];

  /**
   * The names looked up from the name register.
   *
   * @var list<string>
   */
  private array $nameLookups = [];

  /**
   * An exception the WFS client throws, if any.
   */
  private ?WfsException $wfsException = NULL;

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
    $wfs->method('getFeatures')->willReturnCallback(function (string $layer, string $filter, array $properties): array {
      $this->requests[] = [$layer, $filter, array_values($properties)];
      if ($this->wfsException) {
        throw $this->wfsException;
      }
      return $this->features[$layer][$filter] ?? [];
    });

    $names = $this->createMock(NameRegister::class);
    $names->method('lookup')->willReturnCallback(function (string $name): ?NameEntry {
      $this->nameLookups[] = $name;
      return $this->names[$name] ?? NULL;
    });

    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturn(1765000000);

    $this->resolver = new DistrictResolver($wfs, $names, new MemoryBackend($time), $time);
  }

  /**
   * Creates a subject mention.
   *
   * @param \Drupal\helfi_ai\District\MentionType $type
   *   The type.
   * @param string $baseForm
   *   The base form.
   * @param string|null $number
   *   The number.
   * @param \Drupal\helfi_ai\District\MentionRole $role
   *   The role.
   *
   * @return \Drupal\helfi_ai\District\PlaceMention
   *   The mention.
   */
  private static function mention(MentionType $type, string $baseForm, ?string $number = NULL, MentionRole $role = MentionRole::Subject): PlaceMention {
    $text = trim($baseForm . ' ' . $number);
    return new PlaceMention($text, $baseForm, $type, $number, $role);
  }

  /**
   * Resolves one mention and returns its evidence.
   *
   * @param \Drupal\helfi_ai\District\PlaceMention $mention
   *   The mention.
   *
   * @return \Drupal\helfi_ai\District\Evidence
   *   The evidence.
   */
  private function resolveOne(PlaceMention $mention): Evidence {
    $result = $this->resolver->resolve([$mention]);
    $this->assertCount(1, $result->evidence);
    return $result->evidence[0];
  }

  /**
   * District numbers resolve without registers.
   *
   * @param string $value
   *   The number as written.
   * @param list<int> $expected
   *   The expected districts.
   */
  #[TestWith(['47', [47]])]
  #[TestWith(['047', [47]])]
  #[TestWith(['1.', [1]])]
  #[TestWith(['12', [12]])]
  #[TestWith(['1 ja 2', []])]
  #[TestWith(['1–2', []])]
  #[TestWith(['2-3', []])]
  #[TestWith(['0', []])]
  #[TestWith(['60', []])]
  #[TestWith(['ei numero', []])]
  public function testDistrictNumber(string $value, array $expected): void {
    $result = $this->resolver->resolve([self::mention(MentionType::DistrictNumber, $value, $value)]);

    $this->assertSame($expected, $result->districts);
    $this->assertSame($expected, $result->evidence[0]->districts);
    $this->assertNull($result->evidence[0]->source);
    $this->assertSame('district_number', $result->evidence[0]->type);
    $this->assertSame([], $this->requests);
  }

  /**
   * The district of a Helsinki property id is read from the id.
   *
   * @param string $value
   *   The property id as written.
   * @param list<int> $expected
   *   The expected districts.
   */
  #[TestWith(['91-47-201-1', [47]])]
  #[TestWith(['091-047-0201-0001', [47]])]
  #[TestWith(['09104702010001', [47]])]
  #[TestWith(['91-2-1-1', [2]])]
  #[TestWith(["91\u{2011}47\u{2011}201\u{2011}1", [47]])]
  #[TestWith(["91\u{2212}47\u{2212}201\u{2212}1", [47]])]
  #[TestWith(["091\u{2013}049\u{2013}0012\u{2013}0003", [49]])]
  #[TestWith(['Kiinteistö 91-49-12-3', [49]])]
  #[TestWith(['092-047-0201-0001', []])]
  #[TestWith(['49-47-201-1', []])]
  #[TestWith(['09204702010001', []])]
  #[TestWith(['91-401-1-1', []])]
  #[TestWith(['91-0-1-1', []])]
  #[TestWith(['91472011', []])]
  public function testPropertyId(string $value, array $expected): void {
    $evidence = $this->resolveOne(self::mention(MentionType::PropertyId, $value, $value));

    $this->assertSame($expected, $evidence->districts);
    $this->assertNull($evidence->source);
    $this->assertSame([], $this->requests);
  }

  /**
   * A block is looked up by its full id in the block register.
   */
  public function testBlock(): void {
    $this->features['Helsingin_korttelit']["korttelitunnus = '0910470201'"] = [['sijaintialue' => '047']];

    $evidence = $this->resolveOne(self::mention(MentionType::Block, 'kortteli 47201', '47201'));

    $this->assertSame([47], $evidence->districts);
    $this->assertSame('Helsingin_korttelit', $evidence->source);
    $this->assertSame([['Helsingin_korttelit', "korttelitunnus = '0910470201'", ['sijaintialue']]], $this->requests);
  }

  /**
   * A four-digit block has a one-digit district.
   */
  public function testShortBlock(): void {
    $this->features['Helsingin_korttelit']["korttelitunnus = '0910020005'"] = [['sijaintialue' => '002']];

    $this->assertSame([2], $this->resolveOne(self::mention(MentionType::Block, '2005', '2005'))->districts);
  }

  /**
   * A block number of the wrong length is not looked up.
   */
  #[TestWith(['201'])]
  #[TestWith(['470201'])]
  public function testInvalidBlock(string $value): void {
    $this->assertSame([], $this->resolveOne(self::mention(MentionType::Block, $value, $value))->districts);
    $this->assertSame([], $this->requests);
  }

  /**
   * A plan is looked up among plans in force and in progress.
   */
  public function testPlan(): void {
    $this->features['Kaavahakemisto_alue_kaava_voimassa']["kaavatunnus = '12345'"] = [['sijaintialue' => '047,048']];
    $this->features['Kaavahakemisto_alue_kaava_vireilla']["kaavatunnus = '12345'"] = [
      ['sijaintialue' => '048'],
      ['sijaintialue' => 'Ei tiedossa'],
    ];

    $evidence = $this->resolveOne(self::mention(MentionType::PlanNumber, 'asemakaava nro 12345', '12 345'));

    $this->assertSame([47, 48], $evidence->districts);
    $this->assertSame('Kaavahakemisto', $evidence->source);
    $this->assertSame(['Kaavahakemisto_alue_kaava_voimassa', 'Kaavahakemisto_alue_kaava_vireilla'], array_column($this->requests, 0));
  }

  /**
   * A plan without digits is not looked up.
   */
  public function testInvalidPlan(): void {
    $this->assertSame([], $this->resolveOne(self::mention(MentionType::PlanNumber, 'asemakaava', 'uusi'))->districts);
    $this->assertSame([], $this->requests);
  }

  /**
   * An address is looked up in Finnish or Swedish with a normalized number.
   */
  public function testAddress(): void {
    $filter = "katuosoite = 'Mannerheimintie 15b' OR adress = 'Mannerheimintie 15b'";
    $this->features['Osoiteluettelo_piste_rekisteritiedot'][$filter] = [['kaupunginosa_tunnus' => '013']];

    $evidence = $this->resolveOne(self::mention(MentionType::Address, 'Mannerheimintie', '15 B'));

    $this->assertSame([13], $evidence->districts);
    $this->assertSame('Osoiteluettelo_piste_rekisteritiedot', $evidence->source);
    $this->assertSame([['Osoiteluettelo_piste_rekisteritiedot', $filter, ['kaupunginosa_tunnus']]], $this->requests);
    $this->assertSame([], $this->nameLookups);
  }

  /**
   * An address range falls back to its first number.
   */
  public function testAddressRange(): void {
    $this->features['Osoiteluettelo_piste_rekisteritiedot']["katuosoite = 'Kotikatu 11' OR adress = 'Kotikatu 11'"] = [['kaupunginosa_tunnus' => 11]];

    $evidence = $this->resolveOne(self::mention(MentionType::Address, 'Kotikatu', "11 \u{2013} 13"));

    $this->assertSame([11], $evidence->districts);
    $this->assertSame([
      "katuosoite = 'Kotikatu 11-13' OR adress = 'Kotikatu 11-13'",
      "katuosoite = 'Kotikatu 11' OR adress = 'Kotikatu 11'",
    ], array_column($this->requests, 1));
  }

  /**
   * An address that is not in the register counts as a bare street.
   */
  public function testAddressFallsBackToStreet(): void {
    $this->names['Mäkelänkatu'] = new NameEntry([11, 12, 22], FALSE);

    $evidence = $this->resolveOne(self::mention(MentionType::Address, 'Mäkelänkatu', '999'));

    $this->assertSame([11, 12, 22], $evidence->districts);
    $this->assertSame(NameRegister::LAYER, $evidence->source);
    $this->assertSame('address', $evidence->type);
    $this->assertCount(1, $this->requests);
    $this->assertSame(['Mäkelänkatu'], $this->nameLookups);

    // As a street, it does not beat a specific mention.
    $result = $this->resolver->resolve([
      self::mention(MentionType::Address, 'Mäkelänkatu', '999'),
      self::mention(MentionType::DistrictNumber, '47', '47'),
    ]);
    $this->assertSame([47], $result->districts);
  }

  /**
   * An address without a number is looked up as a street only.
   */
  public function testAddressWithoutNumber(): void {
    $this->names['Kotikatu'] = new NameEntry([11], FALSE);

    $this->assertSame([11], $this->resolveOne(self::mention(MentionType::Address, 'Kotikatu'))->districts);
    $this->assertSame([], $this->requests);
  }

  /**
   * An exact district name wins over the name register.
   */
  #[TestWith(['Östersundom', 55])]
  #[TestWith(['Etu-Töölö', 13])]
  #[TestWith(['bortre tölö', 14])]
  public function testDistrictName(string $name, int $expected): void {
    $this->names[$name] = new NameEntry([55, 56, 57, 58, 59], TRUE);

    $result = $this->resolver->resolve([self::mention(MentionType::DistrictName, $name)]);

    $this->assertSame([$expected], $result->districts);
    $this->assertNull($result->evidence[0]->source);
    $this->assertSame([], $this->nameLookups);
  }

  /**
   * Other names come from the name register.
   */
  public function testNamedPlace(): void {
    $this->names['Karhupuisto'] = new NameEntry([11], FALSE);

    $result = $this->resolver->resolve([self::mention(MentionType::NamedPlace, 'Karhupuisto')]);

    $this->assertSame([11], $result->districts);
    $this->assertEquals([new Evidence('Karhupuisto', 'named_place', [11], NameRegister::LAYER)], $result->evidence);
  }

  /**
   * A district name only in the register counts as specific.
   */
  public function testDistrictNameFromRegister(): void {
    $this->names['Kontula'] = new NameEntry([47], FALSE);
    $this->names['Kotikatu'] = new NameEntry([11], FALSE);

    $result = $this->resolver->resolve([
      self::mention(MentionType::Street, 'Kotikatu'),
      self::mention(MentionType::Street, 'Kotikatu'),
      self::mention(MentionType::DistrictName, 'Kontula'),
    ]);

    $this->assertSame([47], $result->districts);
  }

  /**
   * An area name in the register counts as specific.
   */
  public function testSpecificNamedPlace(): void {
    $this->names['Kontula'] = new NameEntry([47], TRUE);
    $this->names['Kotikatu'] = new NameEntry([11], FALSE);

    $result = $this->resolver->resolve([
      self::mention(MentionType::Street, 'Kotikatu'),
      self::mention(MentionType::Street, 'Kotikatu'),
      self::mention(MentionType::NamedPlace, 'Kontula'),
    ]);

    $this->assertSame([47], $result->districts);
  }

  /**
   * Mentions the content is not about are ignored.
   */
  public function testIncidentalMentionsAreIgnored(): void {
    $result = $this->resolver->resolve([
      self::mention(MentionType::Address, 'Työpajankatu', '8', MentionRole::Incidental),
      self::mention(MentionType::DistrictNumber, '10', '10', MentionRole::Incidental),
      self::mention(MentionType::NamedPlace, 'Karhupuisto', NULL, MentionRole::Incidental),
    ]);

    $this->assertEquals(new ResolvedDistricts([], []), $result);
    $this->assertSame([], $this->requests);
    $this->assertSame([], $this->nameLookups);
  }

  /**
   * No mentions give no district.
   */
  public function testNoMentions(): void {
    $this->assertEquals(new ResolvedDistricts([], []), $this->resolver->resolve([]));
  }

  /**
   * Specific mentions decide over any number of streets.
   */
  public function testSpecificBeatsNonSpecific(): void {
    $this->names['Kotikatu'] = new NameEntry([11], FALSE);

    $result = $this->resolver->resolve([
      self::mention(MentionType::Street, 'Kotikatu'),
      self::mention(MentionType::Street, 'Kotikatu'),
      self::mention(MentionType::Street, 'Kotikatu'),
      self::mention(MentionType::DistrictNumber, '47', '47'),
    ]);

    $this->assertSame([47], $result->districts);
  }

  /**
   * Without specific mentions, streets and places decide.
   */
  public function testNonSpecificVotes(): void {
    $this->names['Mäkelänkatu'] = new NameEntry([11, 12, 22], FALSE);
    $this->names['Karhupuisto'] = new NameEntry([11], FALSE);

    $result = $this->resolver->resolve([
      self::mention(MentionType::Street, 'Mäkelänkatu'),
      self::mention(MentionType::NamedPlace, 'Karhupuisto'),
    ]);

    $this->assertSame([11], $result->districts);
  }

  /**
   * A street in more than three districts never votes.
   */
  public function testLongStreetNeverVotes(): void {
    $this->names['Mannerheimintie'] = new NameEntry([2, 4, 13, 14, 15, 29], FALSE);
    $this->names['Nelikatu'] = new NameEntry([11, 12, 22, 23], FALSE);
    $this->names['Kolmikatu'] = new NameEntry([11, 12, 22], FALSE);

    // Alone, it gives no district, but its evidence is kept.
    $result = $this->resolver->resolve([
      self::mention(MentionType::Street, 'Mannerheimintie'),
      self::mention(MentionType::Street, 'Mannerheimintie'),
      self::mention(MentionType::Street, 'Nelikatu'),
    ]);
    $this->assertSame([], $result->districts);
    $this->assertSame([2, 4, 13, 14, 15, 29], $result->evidence[0]->districts);
    $this->assertSame([11, 12, 22, 23], $result->evidence[2]->districts);

    // Its votes do not break a tie either: Mannerheimintie is in 13 but not
    // in 11, and 11 was mentioned first.
    $result = $this->resolver->resolve([
      self::mention(MentionType::DistrictNumber, '11', '11'),
      self::mention(MentionType::DistrictNumber, '13', '13'),
      self::mention(MentionType::Street, 'Mannerheimintie'),
    ]);
    $this->assertSame([11], $result->districts);

    // A street in exactly three districts does vote.
    $result = $this->resolver->resolve([
      self::mention(MentionType::Street, 'Mannerheimintie'),
      self::mention(MentionType::Street, 'Kolmikatu'),
    ]);
    $this->assertSame([11], $result->districts);
  }

  /**
   * A specific mention in several districts splits its vote.
   */
  public function testSplitVotes(): void {
    $this->features['Kaavahakemisto_alue_kaava_voimassa']["kaavatunnus = '12345'"] = [['sijaintialue' => '047,048']];

    // One vote for 49 beats half votes for 47 and 48.
    $result = $this->resolver->resolve([
      self::mention(MentionType::PlanNumber, '12345', '12345'),
      self::mention(MentionType::DistrictNumber, '49', '49'),
    ]);
    $this->assertSame([49], $result->districts);

    // Two plans give 48 a whole vote and it was mentioned before 49.
    $this->features['Kaavahakemisto_alue_kaava_voimassa']["kaavatunnus = '23456'"] = [['sijaintialue' => '048,049']];
    $result = $this->resolver->resolve([
      self::mention(MentionType::PlanNumber, '12345', '12345'),
      self::mention(MentionType::PlanNumber, '23456', '23456'),
    ]);
    $this->assertSame([48], $result->districts);
  }

  /**
   * A tie of specific votes goes to the district with more votes overall.
   */
  public function testTieBreakByAllVotes(): void {
    $this->names['Kotikatu'] = new NameEntry([49], FALSE);

    $result = $this->resolver->resolve([
      self::mention(MentionType::DistrictNumber, '47', '47'),
      self::mention(MentionType::DistrictNumber, '49', '49'),
      self::mention(MentionType::Street, 'Kotikatu'),
    ]);

    $this->assertSame([49], $result->districts);
  }

  /**
   * A full tie goes to the district mentioned first.
   */
  public function testTieBreakByOrder(): void {
    $result = $this->resolver->resolve([
      self::mention(MentionType::DistrictNumber, '49', '49'),
      self::mention(MentionType::DistrictNumber, '47', '47'),
    ]);
    $this->assertSame([49], $result->districts);

    $result = $this->resolver->resolve([
      self::mention(MentionType::DistrictNumber, '47', '47'),
      self::mention(MentionType::DistrictNumber, '49', '49'),
    ]);
    $this->assertSame([47], $result->districts);
  }

  /**
   * Evidence is kept for every subject mention, resolved or not.
   */
  public function testEvidence(): void {
    $this->names['Karhupuisto'] = new NameEntry([11], FALSE);
    $this->features['Helsingin_korttelit']["korttelitunnus = '0910470201'"] = [['sijaintialue' => '047']];

    $result = $this->resolver->resolve([
      new PlaceMention('Karhupuistossa', 'Karhupuisto', MentionType::NamedPlace, NULL, MentionRole::Subject),
      new PlaceMention('Hakaniemessä', 'Hakaniemi', MentionType::NamedPlace, NULL, MentionRole::Incidental),
      new PlaceMention('Olemattomalla tiellä', 'Olematon tie', MentionType::Street, NULL, MentionRole::Subject),
      new PlaceMention('korttelissa 47201', '47201', MentionType::Block, '47201', MentionRole::Subject),
      new PlaceMention('Kallion', 'Kallio', MentionType::DistrictName, NULL, MentionRole::Subject),
    ]);

    $this->assertEquals([
      new Evidence('Karhupuistossa', 'named_place', [11], NameRegister::LAYER),
      new Evidence('Olemattomalla tiellä', 'street', [], NameRegister::LAYER),
      new Evidence('korttelissa 47201', 'block', [47], 'Helsingin_korttelit'),
      new Evidence('Kallion', 'district_name', [11], NULL),
    ], $result->evidence);
    // Specific: 47 (block) and 11 (district name) tie; the park gives 11 more
    // votes overall.
    $this->assertSame([11], $result->districts);
  }

  /**
   * Register values are cached, also when nothing is found.
   */
  public function testCache(): void {
    $this->features['Helsingin_korttelit']["korttelitunnus = '0910470201'"] = [['sijaintialue' => '047']];
    $mentions = [
      self::mention(MentionType::Block, '47201', '47201'),
      self::mention(MentionType::Block, '47999', '47999'),
    ];

    $first = $this->resolver->resolve($mentions);
    $this->features = [];
    $second = $this->resolver->resolve($mentions);

    $this->assertCount(2, $this->requests);
    $this->assertEquals($first, $second);
    $this->assertSame([47], $second->evidence[0]->districts);
    $this->assertSame([], $second->evidence[1]->districts);
  }

  /**
   * Cache entries expire relative to the current time, not the request time.
   */
  public function testCacheExpiryUsesCurrentTime(): void {
    $now = 1765000000;
    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturn($now - 7200);
    $time->method('getCurrentTime')->willReturn($now);
    $cache = new MemoryBackend($time);

    $wfs = $this->createMock(KarttaWfsClient::class);
    $wfs->method('getFeatures')->willReturnCallback(fn (string $layer, string $filter): array =>
      $filter === "korttelitunnus = '0910470201'" ? [['sijaintialue' => '047']] : []);

    $resolver = new DistrictResolver($wfs, $this->createMock(NameRegister::class), $cache, $time);
    $resolver->resolve([
      self::mention(MentionType::Block, '47201', '47201'),
      self::mention(MentionType::Block, '47999', '47999'),
    ]);

    $found = $cache->get('helfi_ai:district:Helsingin_korttelit:' . hash('sha256', '0910470201'));
    $missing = $cache->get('helfi_ai:district:Helsingin_korttelit:' . hash('sha256', '0910470999'));
    $this->assertNotFalse($found);
    $this->assertNotFalse($missing);
    $this->assertSame($now + 604800, $found->expire);
    $this->assertSame($now + 86400, $missing->expire);
  }

  /**
   * A register failure propagates.
   */
  public function testWfsExceptionPropagates(): void {
    $this->wfsException = new WfsException('WFS request to Helsingin_korttelit failed: HTTP 503');

    $this->expectException(WfsException::class);
    $this->expectExceptionMessage('HTTP 503');
    $this->resolver->resolve([
      self::mention(MentionType::DistrictNumber, '47', '47'),
      self::mention(MentionType::Block, '47201', '47201'),
    ]);
  }

  /**
   * A name register failure propagates.
   */
  public function testNameRegisterExceptionPropagates(): void {
    $names = $this->createMock(NameRegister::class);
    $names->method('lookup')->willThrowException(new WfsException('The name register is empty'));
    $time = $this->createMock(TimeInterface::class);
    $resolver = new DistrictResolver($this->createMock(KarttaWfsClient::class), $names, new MemoryBackend($time), $time);

    $this->expectException(WfsException::class);
    $resolver->resolve([self::mention(MentionType::Street, 'Kotikatu')]);
  }

}
