<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Kernel\District;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\helfi_ai\District\DistrictGuess;
use Drupal\helfi_ai\District\DistrictGuesser;
use Drupal\helfi_ai\District\DistrictGuessItem;
use Drupal\helfi_ai\District\DistrictGuessRecord;
use Drupal\helfi_ai\District\DistrictGuessRepository;
use Drupal\helfi_ai\District\Districts;
use Drupal\helfi_ai\District\Evidence;
use Drupal\helfi_ai\District\GuessState;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Tests the district guess table and its processing states.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuessRepository::class)]
#[UsesClass(DistrictGuessItem::class)]
#[UsesClass(DistrictGuessRecord::class)]
#[UsesClass(DistrictGuess::class)]
#[RunTestsInSeparateProcesses]
class DistrictGuessRepositoryTest extends KernelTestBase {

  /**
   * The start time of each test.
   */
  private const int START = 1_800_000_000;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'language',
    'helfi_platform_config',
    'diff',
    'helfi_api_base',
    'config_rewrite',
    'helfi_ai',
  ];

  /**
   * The current time returned by the time service.
   */
  private int $now = self::START;

  /**
   * The repository under test.
   */
  private DistrictGuessRepository $repository;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installSchema('helfi_ai', [DistrictGuessRepository::TABLE]);

    $time = $this->createMock(TimeInterface::class);
    $time->method('getCurrentTime')->willReturnCallback(fn (): int => $this->now);
    $this->container->set('datetime.time', $time);

    $this->repository = $this->container->get(DistrictGuessRepository::class);
  }

  /**
   * Inserts a row directly.
   *
   * @param string $entityId
   *   The entity ID.
   * @param array<string, mixed> $fields
   *   The other fields.
   * @param string $langcode
   *   The language.
   */
  private function insertRow(string $entityId, array $fields, string $langcode = 'fi'): void {
    $this->container->get('database')->insert(DistrictGuessRepository::TABLE)
      ->fields([
        'entity_type' => 'node',
        'entity_id' => $entityId,
        'langcode' => $langcode,
      ] + $fields)
      ->execute();
  }

  /**
   * Reads a row directly.
   *
   * @param string $entityId
   *   The entity ID.
   * @param string $langcode
   *   The language.
   *
   * @return array<string, mixed>|null
   *   The row, or NULL.
   */
  private function row(string $entityId, string $langcode = 'fi'): ?array {
    $row = $this->container->get('database')->select(DistrictGuessRepository::TABLE, 'g')
      ->fields('g')
      ->condition('entity_type', 'node')
      ->condition('entity_id', $entityId)
      ->condition('langcode', $langcode)
      ->execute()
      ?->fetchAssoc();

    return is_array($row) ? $row : NULL;
  }

  /**
   * Counts the rows of the table.
   *
   * @return int
   *   The number of rows.
   */
  private function countRows(): int {
    return (int) $this->container->get('database')->select(DistrictGuessRepository::TABLE, 'g')
      ->countQuery()
      ->execute()
      ?->fetchField();
  }

  /**
   * Builds a guess.
   *
   * @param string $version
   *   The version.
   *
   * @return \Drupal\helfi_ai\District\DistrictGuess
   *   The guess.
   */
  private function guess(string $version = 'v2'): DistrictGuess {
    return new DistrictGuess(
      [Districts::get(49)],
      0.75,
      [new Evidence('Laajasalon kirjasto', 'building', [49], 'servicemap')],
      new \DateTimeImmutable('@' . self::START),
      $version,
    );
  }

  /**
   * Claims one row, failing the test if nothing was claimed.
   *
   * @return \Drupal\helfi_ai\District\DistrictGuessItem
   *   The claimed item.
   */
  private function claimOne(): DistrictGuessItem {
    $items = $this->repository->claim(1);
    $this->assertCount(1, $items);
    return $items[0];
  }

  /**
   * Marking pending inserts a row, resets it, and forcing clears the hashes.
   */
  public function testMarkPending(): void {
    $this->repository->markPending('node', '1', 'fi');
    $row = $this->row('1');
    $this->assertSame(GuessState::Pending->value, $row['state'] ?? NULL);
    $this->assertSame(0, (int) $row['attempts']);
    $this->assertSame(self::START, (int) $row['changed']);

    $this->container->get('database')->update(DistrictGuessRepository::TABLE)
      ->fields([
        'state' => GuessState::Failed->value,
        'attempts' => 3,
        'input_hash' => 'in',
        'failed_hash' => 'fail',
        'district' => 49,
      ])
      ->execute();

    // A save resets the state but keeps the hashes and the last guess.
    $this->now += 10;
    $this->repository->markPending('node', '1', 'fi');
    $row = $this->row('1');
    $this->assertSame(GuessState::Pending->value, $row['state'] ?? NULL);
    $this->assertSame(0, (int) $row['attempts']);
    $this->assertSame(self::START + 10, (int) $row['changed']);
    $this->assertSame('in', $row['input_hash']);
    $this->assertSame('fail', $row['failed_hash']);
    $this->assertSame(49, (int) $row['district']);
    $this->assertSame(1, $this->countRows());

    // Forcing makes the next run guess again.
    $this->repository->markPending('node', '1', 'fi', TRUE);
    $row = $this->row('1');
    $this->assertArrayHasKey('input_hash', $row);
    $this->assertNull($row['input_hash']);
    $this->assertNull($row['failed_hash']);
    $this->assertSame(49, (int) $row['district']);
    // The second save within the same second still moves the time forward.
    $this->assertSame(self::START + 11, (int) $row['changed']);

    // Another translation gets its own row with the current time.
    $this->repository->markPending('node', '1', 'sv');
    $this->assertSame(2, $this->countRows());
    $this->assertSame(self::START + 10, (int) ($this->row('1', 'sv')['changed'] ?? 0));
  }

  /**
   * Marking pending within the same second always moves the time forward.
   */
  public function testMarkPendingSameSecond(): void {
    $this->repository->markPending('node', '1', 'fi');
    $this->assertSame(self::START, (int) ($this->row('1')['changed'] ?? 0));

    $this->repository->markPending('node', '1', 'fi');
    $this->assertSame(self::START + 1, (int) ($this->row('1')['changed'] ?? 0));

    $this->repository->markPending('node', '1', 'fi');
    $this->assertSame(self::START + 2, (int) ($this->row('1')['changed'] ?? 0));

    // A time ahead of the clock still moves forward.
    $this->container->get('database')->update(DistrictGuessRepository::TABLE)
      ->fields(['changed' => self::START + 50])
      ->execute();
    $this->repository->markPending('node', '1', 'fi');
    $this->assertSame(self::START + 51, (int) ($this->row('1')['changed'] ?? 0));

    // Once the clock passes the stored time, the current time is used.
    $this->now = self::START + 100;
    $this->repository->markPending('node', '1', 'fi');
    $this->assertSame(self::START + 100, (int) ($this->row('1')['changed'] ?? 0));
    $this->assertSame(1, $this->countRows());
  }

  /**
   * Loading maps the columns of the row.
   */
  public function testLoad(): void {
    $this->assertNull($this->repository->load('node', '1', 'fi'));

    $guess = $this->guess();
    $this->insertRow('1', [
      'state' => GuessState::Ready->value,
      'attempts' => 2,
      'changed' => 123,
      'input_hash' => 'in',
      'failed_hash' => 'fail',
      'version' => 'v2',
      'district' => 49,
      'data' => json_encode($guess->toArray()),
      'message' => 'Boom',
    ]);

    $record = $this->repository->load('node', '1', 'fi');
    $this->assertInstanceOf(DistrictGuessRecord::class, $record);
    $this->assertSame(GuessState::Ready, $record->state);
    $this->assertSame(2, $record->attempts);
    $this->assertSame(123, $record->changed);
    $this->assertSame('in', $record->inputHash);
    $this->assertSame('fail', $record->failedHash);
    $this->assertSame('v2', $record->version);
    $this->assertSame(49, $record->district);
    $this->assertSame('Boom', $record->message);

    // Another language or entity has no record.
    $this->assertNull($this->repository->load('node', '1', 'sv'));
    $this->assertNull($this->repository->load('node', '2', 'fi'));

    // A pending row without a guess.
    $this->insertRow('2', ['state' => GuessState::Pending->value, 'changed' => 5]);
    $record = $this->repository->load('node', '2', 'fi');
    $this->assertNotNull($record);
    $this->assertSame(GuessState::Pending, $record->state);
    $this->assertNull($record->inputHash);
    $this->assertNull($record->failedHash);
    $this->assertNull($record->version);
    $this->assertNull($record->district);
    $this->assertNull($record->message);
  }

  /**
   * Loading without the table returns NULL instead of throwing.
   */
  public function testLoadWithoutTable(): void {
    $this->container->get('database')->schema()->dropTable(DistrictGuessRepository::TABLE);

    $this->assertNull($this->repository->load('node', '1', 'fi'));
  }

  /**
   * New pending rows are claimed immediately.
   */
  public function testClaimNewPending(): void {
    $this->repository->markPending('node', '1', 'fi');

    // Claimed in the same second as the save, so the claim is one later.
    $item = $this->claimOne();
    $this->assertEquals(new DistrictGuessItem('node', '1', 'fi', self::START + 1), $item);
    $row = $this->row('1');
    $this->assertSame(GuessState::Processing->value, $row['state'] ?? NULL);
    $this->assertSame(0, (int) $row['attempts']);
    $this->assertSame(self::START + 1, (int) $row['changed']);
    $this->assertNull($row['message']);

    // A save claimed in a later second gets the current time as its claim.
    $this->repository->markPending('node', '2', 'fi');
    $this->now = self::START + 30;
    $item = $this->claimOne();
    $this->assertSame('2', $item->entityId);
    $this->assertSame(self::START + 30, $item->claim);
    $this->assertSame(self::START + 30, (int) ($this->row('2')['changed'] ?? 0));

    // A row being processed is not claimed again within the stale window.
    $this->now = self::START + 1 + DistrictGuessRepository::STALE_WINDOW;
    $this->assertSame([], $this->repository->claim(10));
  }

  /**
   * Failed rows wait for the back-off before they are claimed again.
   */
  public function testClaimRespectsBackOff(): void {
    $database = $this->container->get('database');

    foreach ([1 => 900, 2 => 1800, 3 => 3600, 4 => 7200] as $attempts => $delay) {
      $database->delete(DistrictGuessRepository::TABLE)->execute();
      $this->insertRow((string) $attempts, [
        'state' => GuessState::Pending->value,
        'attempts' => $attempts,
        'changed' => self::START,
      ]);

      $this->now = self::START + $delay - 1;
      $this->assertSame([], $this->repository->claim(10), "Attempt $attempts is not claimable before $delay seconds.");

      $this->now = self::START + $delay;
      $items = $this->repository->claim(10);
      $this->assertCount(1, $items, "Attempt $attempts is claimable after $delay seconds.");
      $this->assertSame((string) $attempts, $items[0]->entityId);
      $this->assertSame(self::START + $delay, $items[0]->claim);

      // Claiming keeps the attempts of a back-off retry.
      $row = $this->row((string) $attempts);
      $this->assertSame($attempts, (int) ($row['attempts'] ?? 0));
      $this->assertSame(GuessState::Processing->value, $row['state'] ?? NULL);
    }
  }

  /**
   * An unfinished guess is claimed again without counting another attempt.
   *
   * The attempt was counted when the guess started.
   */
  public function testClaimReclaimsStaleProcessing(): void {
    $this->insertRow('1', [
      'state' => GuessState::Processing->value,
      'attempts' => 1,
      'changed' => self::START,
    ]);

    $this->now = self::START + DistrictGuessRepository::STALE_WINDOW;
    $this->assertSame([], $this->repository->claim(10));

    $this->now++;
    $item = $this->claimOne();
    $this->assertSame($this->now, $item->claim);
    $row = $this->row('1');
    $this->assertSame(GuessState::Processing->value, $row['state'] ?? NULL);
    $this->assertSame(1, (int) $row['attempts']);
    $this->assertSame($this->now, (int) $row['changed']);
    $this->assertSame('The guess did not finish.', $row['message']);
  }

  /**
   * An unfinished guess on its last attempt fails permanently.
   */
  public function testClaimFailsStaleProcessingAtMaxAttempts(): void {
    $this->insertRow('1', [
      'state' => GuessState::Processing->value,
      'attempts' => DistrictGuessRepository::MAX_ATTEMPTS,
      'changed' => self::START,
    ]);

    $this->now = self::START + DistrictGuessRepository::STALE_WINDOW + 1;
    $this->assertSame([], $this->repository->claim(10));

    $row = $this->row('1');
    $this->assertSame(GuessState::Failed->value, $row['state'] ?? NULL);
    $this->assertSame(DistrictGuessRepository::MAX_ATTEMPTS, (int) $row['attempts']);
    $this->assertSame('The guess did not finish.', $row['message']);

    // A failed row is never claimed again.
    $this->now += 365 * 86400;
    $this->assertSame([], $this->repository->claim(10));
  }

  /**
   * Claiming takes the oldest rows first, up to the limit.
   */
  public function testClaimLimitAndOrder(): void {
    $this->insertRow('1', ['state' => GuessState::Pending->value, 'changed' => self::START - 10]);
    $this->insertRow('2', ['state' => GuessState::Pending->value, 'changed' => self::START - 30]);
    $this->insertRow('3', ['state' => GuessState::Pending->value, 'changed' => self::START - 20]);
    $this->insertRow('4', ['state' => GuessState::Ready->value, 'changed' => self::START - 40]);
    $this->insertRow('5', ['state' => GuessState::Failed->value, 'changed' => self::START - 50]);

    $ids = fn (array $items): array => array_map(fn (DistrictGuessItem $item) => $item->entityId, $items);
    $this->assertSame(['2', '3'], $ids($this->repository->claim(2)));
    $this->assertSame(['1'], $ids($this->repository->claim(2)));
    $this->assertSame([], $this->repository->claim(2));
    $this->assertSame(GuessState::Ready->value, $this->row('4')['state'] ?? NULL);
    $this->assertSame(GuessState::Failed->value, $this->row('5')['state'] ?? NULL);
  }

  /**
   * Beginning renews a current claim only.
   */
  public function testBegin(): void {
    $this->repository->markPending('node', '1', 'fi');
    $item = $this->claimOne();
    $this->assertSame(self::START + 1, $item->claim);

    // A later second renews the claim to the current time.
    $this->now += 100;
    $renewed = $this->repository->begin($item);
    $this->assertNotNull($renewed);
    $this->assertEquals(new DistrictGuessItem('node', '1', 'fi', self::START + 100), $renewed);
    $this->assertSame(self::START + 100, (int) ($this->row('1')['changed'] ?? 0));
    // The attempt is counted when it starts.
    $this->assertSame(1, (int) ($this->row('1')['attempts'] ?? 0));
    $this->assertSame(GuessState::Processing->value, $this->row('1')['state'] ?? NULL);

    // The old claim is no longer current.
    $this->assertNull($this->repository->begin($item));
    $this->assertSame(1, (int) ($this->row('1')['attempts'] ?? 0));

    // Beginning again in the same second still moves the claim forward.
    $again = $this->repository->begin($renewed);
    $this->assertNotNull($again);
    $this->assertSame(self::START + 101, $again->claim);
    $this->assertSame(self::START + 101, (int) ($this->row('1')['changed'] ?? 0));
    $this->assertNull($this->repository->begin($renewed));

    // A save in between.
    $this->repository->markPending('node', '1', 'fi');
    $this->assertSame(self::START + 102, (int) ($this->row('1')['changed'] ?? 0));
    $this->assertNull($this->repository->begin($again));
    $this->assertSame(GuessState::Pending->value, $this->row('1')['state'] ?? NULL);
    $this->assertSame(self::START + 102, (int) ($this->row('1')['changed'] ?? 0));

    // A deleted row.
    $this->now += 100;
    $item = $this->claimOne();
    $this->assertSame(self::START + 200, $item->claim);
    $this->repository->deleteEntity('node', '1');
    $this->assertNull($this->repository->begin($item));
    $this->assertNull($this->row('1'));

    // A stale claim taken over by a new claim.
    $this->repository->markPending('node', '2', 'fi');
    $item = $this->claimOne();
    $this->assertSame(self::START + 201, $item->claim);
    $this->now = $item->claim + DistrictGuessRepository::STALE_WINDOW + 1;
    $new = $this->claimOne();
    $this->assertSame($this->now, $new->claim);
    $this->assertNull($this->repository->begin($item));
    $this->assertNotNull($this->repository->begin($new));
  }

  /**
   * A save and a new claim within the same second never reuse a claim.
   *
   * All steps happen in the same second, so only the strictly increasing
   * claims keep the first guess from overwriting the save made during it.
   */
  public function testSameSecondClaims(): void {
    $this->repository->markPending('node', '1', 'fi');
    $this->assertSame(self::START, (int) ($this->row('1')['changed'] ?? 0));

    $first = $this->claimOne();
    $this->assertSame(self::START + 1, $first->claim);

    $renewed = $this->repository->begin($first);
    $this->assertNotNull($renewed);
    $this->assertSame(self::START + 2, $renewed->claim);
    $this->assertSame(self::START + 2, (int) ($this->row('1')['changed'] ?? 0));

    // An editor saves while the first guess runs.
    $this->repository->markPending('node', '1', 'fi');
    $row = $this->row('1');
    $this->assertSame(GuessState::Pending->value, $row['state'] ?? NULL);
    $this->assertSame(self::START + 3, (int) $row['changed']);

    $second = $this->claimOne();
    $this->assertSame(self::START + 4, $second->claim);
    $this->assertNotSame($renewed->claim, $second->claim);
    $this->assertNotSame($first->claim, $second->claim);
    $this->assertSame(self::START, $this->now);

    // The first guess finishes, but its claim is no longer current.
    $before = $this->row('1');
    $this->assertFalse($this->repository->complete($renewed, $this->guess(), 'first'));
    $this->assertFalse($this->repository->complete($first, $this->guess(), 'first'));
    $this->assertNull($this->repository->begin($renewed));
    $this->assertSame($before, $this->row('1'));
    $this->assertNull($before['input_hash'] ?? NULL);
    $this->assertNull($before['district'] ?? NULL);

    // The second guess is stored.
    $this->assertTrue($this->repository->complete($second, $this->guess(), 'second'));
    $row = $this->row('1');
    $this->assertSame(GuessState::Ready->value, $row['state'] ?? NULL);
    $this->assertSame('second', $row['input_hash']);
  }

  /**
   * A claim never matches again, even after a guess completes.
   *
   * A slow first guess keeps its renewed claim while a second guess
   * completes and the editor saves again, all within the same second. The
   * third claim must not equal the claim of the first guess, or the first
   * guess would overwrite the third with a result of outdated text.
   */
  public function testSameSecondClaimNeverMatchesAfterComplete(): void {
    $this->repository->markPending('node', '1', 'fi');
    $first = $this->repository->begin($this->claimOne());
    $this->assertNotNull($first);

    $this->repository->markPending('node', '1', 'fi');
    $second = $this->repository->begin($this->claimOne());
    $this->assertNotNull($second);
    $this->assertTrue($this->repository->complete($second, $this->guess(), 'second'));

    $this->repository->markPending('node', '1', 'fi');
    $third = $this->claimOne();
    $this->assertSame(self::START, $this->now);
    $this->assertSame([self::START + 2, self::START + 5], [$first->claim, $second->claim]);
    $this->assertFalse($this->repository->complete($first, $this->guess('v-old'), 'first'), sprintf('The first claim %d matched again as the third claim %d.', $first->claim, $third->claim));
    $this->assertNotSame($first->claim, $third->claim);
    $this->assertSame('second', $this->row('1')['input_hash'] ?? NULL);
  }

  /**
   * Completing stores the guess while the claim is current.
   */
  public function testComplete(): void {
    $this->repository->markPending('node', '1', 'fi');
    $this->container->get('database')->update(DistrictGuessRepository::TABLE)
      ->fields(['failed_hash' => 'old-fail', 'message' => 'Old error'])
      ->execute();
    $item = $this->claimOne();

    $this->now += 20;
    $guess = $this->guess();
    $this->assertTrue($this->repository->complete($item, $guess, 'hash'));

    $row = $this->row('1');
    $this->assertSame(GuessState::Ready->value, $row['state'] ?? NULL);
    $this->assertSame(0, (int) $row['attempts']);
    $this->assertSame($this->now, (int) $row['changed']);
    $this->assertSame('hash', $row['input_hash']);
    $this->assertNull($row['failed_hash']);
    $this->assertSame('v2', $row['version']);
    $this->assertSame(49, (int) $row['district']);
    $this->assertSame($guess->toArray(), json_decode((string) $row['data'], TRUE));
    $this->assertNull($row['message']);

    // The claim is used up.
    $this->assertFalse($this->repository->complete($item, $this->guess('v3'), 'other'));
    $this->assertSame($row, $this->row('1'));
  }

  /**
   * A guess without districts stores no district.
   */
  public function testCompleteWithoutDistrict(): void {
    $this->repository->markPending('node', '1', 'fi');
    $item = $this->claimOne();

    $guess = new DistrictGuess([], 0.1, [], new \DateTimeImmutable(), 'v2');
    $this->assertTrue($this->repository->complete($item, $guess, 'hash'));
    $row = $this->row('1');
    $this->assertSame(GuessState::Ready->value, $row['state'] ?? NULL);
    $this->assertNull($row['district']);
  }

  /**
   * An outdated claim does not overwrite a newer save.
   */
  public function testCompleteWithOutdatedClaim(): void {
    $this->repository->markPending('node', '1', 'fi');
    $item = $this->claimOne();

    // The node is saved while guessing.
    $this->now += 5;
    $this->repository->markPending('node', '1', 'fi');
    $before = $this->row('1');

    $this->now += 5;
    $this->assertFalse($this->repository->complete($item, $this->guess(), 'hash'));
    $this->assertSame($before, $this->row('1'));
    $this->assertSame(GuessState::Pending->value, $before['state'] ?? NULL);
  }

  /**
   * Marking ready keeps the previous guess.
   */
  public function testMarkReady(): void {
    $this->insertRow('1', [
      'state' => GuessState::Pending->value,
      'attempts' => 2,
      'changed' => self::START - 3600,
      'input_hash' => 'hash',
      'version' => 'v1',
      'district' => 12,
      'message' => 'Old error',
    ]);
    $item = $this->claimOne();

    $this->now += 7;
    $this->assertTrue($this->repository->markReady($item));
    $row = $this->row('1');
    $this->assertSame(GuessState::Ready->value, $row['state'] ?? NULL);
    $this->assertSame(0, (int) $row['attempts']);
    $this->assertSame($this->now, (int) $row['changed']);
    $this->assertNull($row['message']);
    $this->assertSame('hash', $row['input_hash']);
    $this->assertSame('v1', $row['version']);
    $this->assertSame(12, (int) $row['district']);

    $this->assertFalse($this->repository->markReady($item));
  }

  /**
   * A failed attempt puts the row back for a retry.
   */
  public function testRecordFailure(): void {
    $this->repository->markPending('node', '1', 'fi');
    $item = $this->repository->begin($this->claimOne());
    $this->assertNotNull($item);

    $this->now += 3;
    $this->assertTrue($this->repository->recordFailure($item, 'Timeout'));
    $row = $this->row('1');
    $this->assertSame(GuessState::Pending->value, $row['state'] ?? NULL);
    $this->assertSame(1, (int) $row['attempts']);
    $this->assertSame($this->now, (int) $row['changed']);
    $this->assertSame('Timeout', $row['message']);

    // The claim is used up.
    $this->assertFalse($this->repository->recordFailure($item, 'Again'));
    $this->assertSame(1, (int) ($this->row('1')['attempts'] ?? 0));

    // The second attempt after the back-off.
    $this->now += DistrictGuessRepository::RETRY_DELAY;
    $item = $this->repository->begin($this->claimOne());
    $this->assertNotNull($item);
    $this->assertTrue($this->repository->recordFailure($item, str_repeat('x', 2000)));
    $this->assertSame(2, (int) ($this->row('1')['attempts'] ?? 0));
    $this->assertSame(1024, mb_strlen((string) ($this->row('1')['message'] ?? '')));
  }

  /**
   * Marking failed records the failed text and keeps the previous guess.
   */
  public function testMarkFailed(): void {
    $this->insertRow('1', [
      'state' => GuessState::Pending->value,
      'changed' => self::START,
      'input_hash' => 'old',
      'district' => 12,
    ]);
    $item = $this->claimOne();

    $this->assertTrue($this->repository->markFailed($item, 'new', 'Rejected'));
    $row = $this->row('1');
    $this->assertSame(GuessState::Failed->value, $row['state'] ?? NULL);
    $this->assertSame('new', $row['failed_hash']);
    $this->assertSame('Rejected', $row['message']);
    $this->assertSame('old', $row['input_hash']);
    $this->assertSame(12, (int) $row['district']);
    $this->assertFalse($this->repository->markFailed($item, 'new', 'Again'));

    // The text could not be read.
    $this->repository->markPending('node', '2', 'fi');
    $item = $this->claimOne();
    $this->assertTrue($this->repository->markFailed($item, NULL, 'No text'));
    $row = $this->row('2');
    $this->assertSame(GuessState::Failed->value, $row['state'] ?? NULL);
    $this->assertNull($row['failed_hash']);
    $this->assertSame('No text', $row['message']);
  }

  /**
   * A claimed row is deleted only with the current claim.
   */
  public function testDeleteClaimed(): void {
    $this->repository->markPending('node', '1', 'fi');
    $item = $this->claimOne();

    // A save in between keeps the row.
    $this->now += 1;
    $this->repository->markPending('node', '1', 'fi');
    $this->assertFalse($this->repository->deleteClaimed($item));
    $this->assertNotNull($this->row('1'));

    $item = $this->claimOne();
    $this->assertFalse($this->repository->deleteClaimed(new DistrictGuessItem('node', '1', 'fi', $item->claim - 1)));
    $this->assertTrue($this->repository->deleteClaimed($item));
    $this->assertNull($this->row('1'));
    $this->assertFalse($this->repository->deleteClaimed($item));
  }

  /**
   * Deleting a translation or an entity removes only its rows.
   */
  public function testDeleteTranslationAndEntity(): void {
    $this->repository->markPending('node', '1', 'fi');
    $this->repository->markPending('node', '1', 'sv');
    $this->repository->markPending('node', '2', 'fi');
    $this->repository->markPending('tpr_service', '1', 'fi');

    $this->repository->deleteTranslation('node', '1', 'sv');
    $this->assertNull($this->row('1', 'sv'));
    $this->assertNotNull($this->row('1', 'fi'));
    $this->assertSame(3, $this->countRows());

    $this->repository->markPending('node', '1', 'sv');
    $this->repository->deleteEntity('node', '1');
    $this->assertNull($this->row('1', 'fi'));
    $this->assertNull($this->row('1', 'sv'));
    $this->assertNotNull($this->row('2'));
    $this->assertNotNull($this->repository->load('tpr_service', '1', 'fi'));
    $this->assertSame(2, $this->countRows());
  }

  /**
   * Rows are found by state, version, language and limit.
   */
  public function testFindKeys(): void {
    $this->insertRow('1', ['state' => GuessState::Ready->value, 'version' => 'v1']);
    $this->insertRow('1', ['state' => GuessState::Ready->value, 'version' => 'v2'], 'sv');
    $this->insertRow('2', ['state' => GuessState::Ready->value]);
    $this->insertRow('3', ['state' => GuessState::Failed->value, 'version' => 'v1']);
    $this->insertRow('10', ['state' => GuessState::Ready->value, 'version' => 'v2']);

    $key = fn (string $id, string $langcode = 'fi'): array => [
      'entity_type' => 'node',
      'entity_id' => $id,
      'langcode' => $langcode,
    ];

    $this->assertSame(
      [$key('1'), $key('1', 'sv'), $key('10'), $key('2')],
      $this->repository->findKeys(GuessState::Ready),
    );
    $this->assertSame([$key('3')], $this->repository->findKeys(GuessState::Failed));
    $this->assertSame([], $this->repository->findKeys(GuessState::Pending));

    // A row without a version is outdated too.
    $this->assertSame(
      [$key('1'), $key('2')],
      $this->repository->findKeys(GuessState::Ready, 'v2'),
    );
    $this->assertSame([$key('1', 'sv')], $this->repository->findKeys(GuessState::Ready, NULL, 'sv'));
    $this->assertSame([], $this->repository->findKeys(GuessState::Ready, 'v2', 'sv'));
    $this->assertSame([$key('1'), $key('1', 'sv')], $this->repository->findKeys(GuessState::Ready, NULL, NULL, 2));
  }

  /**
   * Waiting in the queue past the stale window costs no attempt.
   */
  public function testWaitingInQueueCostsNoAttempt(): void {
    $this->repository->markPending('node', '1', 'fi');
    $waiting = $this->claimOne();

    // The item is still queued when the stale window ends, many times over.
    for ($i = 1; $i <= DistrictGuessRepository::MAX_ATTEMPTS + 1; $i++) {
      $this->now += DistrictGuessRepository::STALE_WINDOW + 60;
      $item = $this->claimOne();
      $row = $this->row('1');
      $this->assertSame(GuessState::Processing->value, $row['state'] ?? NULL);
      $this->assertSame(0, (int) $row['attempts']);
    }

    // Only the latest claim can start.
    $this->assertNull($this->repository->begin($waiting));
    $started = $this->repository->begin($item);
    $this->assertNotNull($started);
    $this->assertSame(1, (int) ($this->row('1')['attempts'] ?? 0));
    $this->assertTrue($this->repository->complete($started, $this->guess(), 'hash'));
    $this->assertSame(0, (int) ($this->row('1')['attempts'] ?? 0));
  }

  /**
   * A guess that never finishes fails after the allowed number of starts.
   */
  public function testCrashLoopFails(): void {
    $this->repository->markPending('node', '1', 'fi');

    for ($attempt = 1; $attempt <= DistrictGuessRepository::MAX_ATTEMPTS; $attempt++) {
      $item = $this->claimOne();
      // The runner crashes after starting the guess.
      $this->assertNotNull($this->repository->begin($item));
      $this->assertSame($attempt, (int) ($this->row('1')['attempts'] ?? 0));
      $this->now += DistrictGuessRepository::STALE_WINDOW + 60;
    }

    $this->assertSame([], $this->repository->claim(10));
    $row = $this->row('1');
    $this->assertSame(GuessState::Failed->value, $row['state'] ?? NULL);
    $this->assertSame(DistrictGuessRepository::MAX_ATTEMPTS, (int) $row['attempts']);
    $this->assertSame('The guess did not finish.', $row['message']);
  }

  /**
   * Releasing puts a started row back to pending without the attempt.
   */
  public function testRelease(): void {
    $this->insertRow('1', [
      'state' => GuessState::Pending->value,
      'attempts' => 2,
      'changed' => self::START - 7200,
      'input_hash' => 'hash',
      'district' => 12,
    ]);
    $item = $this->repository->begin($this->claimOne());
    $this->assertNotNull($item);
    $this->assertSame(3, (int) ($this->row('1')['attempts'] ?? 0));

    $this->now += 5;
    $this->assertTrue($this->repository->release($item));
    $row = $this->row('1');
    $this->assertSame(GuessState::Pending->value, $row['state'] ?? NULL);
    $this->assertSame(2, (int) $row['attempts']);
    $this->assertSame($this->now, (int) $row['changed']);
    $this->assertSame('hash', $row['input_hash']);
    $this->assertSame(12, (int) $row['district']);

    // The claim is used up.
    $this->assertFalse($this->repository->release($item));
    $this->assertSame(2, (int) ($this->row('1')['attempts'] ?? 0));

    // The back-off of the earlier failures still applies.
    $this->assertSame([], $this->repository->claim(10));
    $this->now += 2 * DistrictGuessRepository::RETRY_DELAY;
    $this->assertSame('1', $this->claimOne()->entityId);

    // A row without earlier failures is claimable again at once.
    $this->repository->markPending('node', '2', 'fi');
    $item = $this->repository->begin($this->claimOne());
    $this->assertNotNull($item);
    $this->assertTrue($this->repository->release($item));
    $this->assertSame(0, (int) ($this->row('2')['attempts'] ?? 0));
    $this->assertSame('2', $this->claimOne()->entityId);
  }

  /**
   * Marking skipped clears the guess and keeps the row.
   */
  public function testMarkSkipped(): void {
    $this->insertRow('1', [
      'state' => GuessState::Pending->value,
      'attempts' => 2,
      'changed' => self::START - 7200,
      'input_hash' => 'hash',
      'failed_hash' => 'fail',
      'version' => 'old',
      'district' => 12,
      'data' => '{}',
      'message' => 'Old error',
    ]);
    $item = $this->repository->begin($this->claimOne());
    $this->assertNotNull($item);

    $this->assertTrue($this->repository->markSkipped($item));
    $row = $this->row('1');
    $this->assertSame(GuessState::Ready->value, $row['state'] ?? NULL);
    $this->assertSame(0, (int) $row['attempts']);
    $this->assertNull($row['input_hash']);
    $this->assertNull($row['failed_hash']);
    $this->assertSame(DistrictGuesser::VERSION, $row['version']);
    $this->assertNull($row['district']);
    $this->assertNull($row['data']);
    $this->assertNull($row['message']);

    // Not an outdated guess, and the claim is used up.
    $this->assertSame([], $this->repository->findKeys(GuessState::Ready, DistrictGuesser::VERSION));
    $this->assertFalse($this->repository->markSkipped($item));
  }

}
