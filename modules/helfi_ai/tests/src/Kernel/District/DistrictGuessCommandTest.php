<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Kernel\District;

use Drupal\Core\Database\Statement\FetchAs;
use Drupal\helfi_ai\District\DistrictGuesser;
use Drupal\helfi_ai\District\DistrictGuessRepository;
use Drupal\helfi_ai\District\DistrictGuessScheduler;
use Drupal\helfi_ai\District\GuessState;
use Drupal\helfi_ai\Drush\Commands\DistrictGuessCommand;
use Drupal\helfi_api_base\Environment\EnvironmentEnum;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\helfi_api_base\Traits\EnvironmentResolverTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests the command that marks node translations for district guessing.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuessCommand::class)]
#[UsesClass(DistrictGuessRepository::class)]
#[UsesClass(DistrictGuessScheduler::class)]
#[RunTestsInSeparateProcesses]
class DistrictGuessCommandTest extends EntityKernelTestBase {

  use EnvironmentResolverTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'helfi_platform_config',
    'diff',
    'helfi_api_base',
    'config_rewrite',
    'node',
    'language',
    'helfi_ai',
    'helfi_ai_district_test',
    'system',
  ];

  /**
   * A page with a Finnish translation.
   */
  private NodeInterface $page;

  /**
   * An article.
   */
  private NodeInterface $article;

  /**
   * A page that was last changed long ago.
   */
  private NodeInterface $oldPage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->setActiveProject(Project::ASUMINEN, EnvironmentEnum::Test);
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('helfi_platform_config', ['helfi_entity_task']);
    $this->installSchema('helfi_ai', [DistrictGuessRepository::TABLE]);
    $this->installConfig(['system', 'language', 'helfi_ai']);

    ConfigurableLanguage::createFromLangcode('fi')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();

    $this->page = Node::create(['type' => 'page', 'title' => 'Page']);
    $this->page->addTranslation('fi', ['title' => 'Sivu']);
    $this->page->save();
    $this->article = Node::create(['type' => 'article', 'title' => 'Article']);
    $this->article->save();
    $this->oldPage = Node::create(['type' => 'page', 'title' => 'Old page']);
    $this->oldPage->save();

    $this->container->get('database')->update('node_field_data')
      ->fields(['changed' => strtotime('2015-06-01')])
      ->condition('nid', $this->oldPage->id())
      ->execute();

    // Saving marks the translations; start each test from an empty table.
    $this->container->get('database')->truncate(DistrictGuessRepository::TABLE)->execute();
  }

  /**
   * Runs the command.
   *
   * @param array<string, string|bool> $options
   *   The command options, keyed by option name with the leading dashes.
   *
   * @return \Symfony\Component\Console\Tester\CommandTester
   *   The tester, after the run.
   */
  private function runCommand(array $options = []): CommandTester {
    $tester = new CommandTester(DistrictGuessCommand::create($this->container));
    $tester->execute($options);
    return $tester;
  }

  /**
   * Gets the guess table rows.
   *
   * @return array<string, array<string, mixed>>
   *   The rows, keyed by "entity_id:langcode".
   */
  private function rows(): array {
    $rows = [];
    $result = $this->container->get('database')->select(DistrictGuessRepository::TABLE, 'g')
      ->fields('g')
      ->execute();
    $this->assertNotNull($result);
    foreach ($result->fetchAll(FetchAs::Associative) as $row) {
      $rows[$row['entity_id'] . ':' . $row['langcode']] = $row;
    }
    ksort($rows);
    return $rows;
  }

  /**
   * Gets the keys of the guess table rows in a state.
   *
   * @param \Drupal\helfi_ai\District\GuessState $state
   *   The state.
   *
   * @return list<string>
   *   The "entity_id:langcode" keys, sorted.
   */
  private function keysIn(GuessState $state): array {
    return array_keys(array_filter($this->rows(), static fn (array $row) => $row['state'] === $state->value));
  }

  /**
   * Inserts a guess table row.
   *
   * @param string $entityId
   *   The entity ID.
   * @param string $langcode
   *   The language.
   * @param \Drupal\helfi_ai\District\GuessState $state
   *   The state.
   * @param string|null $version
   *   The version.
   */
  private function insertRow(string $entityId, string $langcode, GuessState $state, ?string $version): void {
    $this->container->get('database')->insert(DistrictGuessRepository::TABLE)
      ->fields([
        'entity_type' => 'node',
        'entity_id' => $entityId,
        'langcode' => $langcode,
        'state' => $state->value,
        'attempts' => $state === GuessState::Failed ? DistrictGuessRepository::MAX_ATTEMPTS : 0,
        'changed' => 1000,
        'input_hash' => 'input-' . $entityId,
        'failed_hash' => $state === GuessState::Failed ? 'failed-' . $entityId : NULL,
        'version' => $version,
        'district' => 11,
      ])
      ->execute();
  }

  /**
   * Inserts rows in every state, with current and other versions.
   */
  private function insertStateRows(): void {
    $this->insertRow('101', 'fi', GuessState::Ready, DistrictGuesser::VERSION);
    $this->insertRow('102', 'fi', GuessState::Ready, 'place-relevance@0');
    $this->insertRow('103', 'sv', GuessState::Ready, NULL);
    $this->insertRow('104', 'fi', GuessState::Failed, 'place-relevance@0');
    $this->insertRow('105', 'sv', GuessState::Failed, DistrictGuesser::VERSION);
    $this->insertRow('106', 'fi', GuessState::Pending, 'place-relevance@0');
    $this->insertRow('107', 'fi', GuessState::Processing, 'place-relevance@0');
  }

  /**
   * Nothing is marked when no module subscribes to the input event.
   */
  public function testNoSubscribers(): void {
    $this->disableModules(['helfi_ai_district_test']);

    $tester = $this->runCommand();
    $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    $this->assertStringContainsString('No module subscribes', $tester->getDisplay());
    $this->assertSame([], $this->rows());
  }

  /**
   * All translations are marked pending without options.
   */
  public function testMarksAllTranslations(): void {
    $tester = $this->runCommand();
    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertStringContainsString('4 translations marked', $tester->getDisplay());

    $page = $this->page->id();
    $article = $this->article->id();
    $old = $this->oldPage->id();
    $expected = ["$page:en", "$page:fi", "$article:en", "$old:en"];
    sort($expected);
    $this->assertSame($expected, $this->keysIn(GuessState::Pending));
    $this->assertSame($expected, array_keys($this->rows()));
  }

  /**
   * A dry run counts the translations but marks nothing.
   */
  public function testDryRun(): void {
    $tester = $this->runCommand(['--dry-run' => TRUE]);
    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertStringContainsString('4 translations would be marked', $tester->getDisplay());
    $this->assertSame([], $this->rows());
  }

  /**
   * The bundle, node, language, date and limit options select translations.
   */
  public function testFilters(): void {
    $page = $this->page->id();
    $article = $this->article->id();
    $old = $this->oldPage->id();
    $database = $this->container->get('database');

    $this->runCommand(['--bundle' => 'article']);
    $this->assertSame(["$article:en"], array_keys($this->rows()));
    $database->truncate(DistrictGuessRepository::TABLE)->execute();

    $this->runCommand(['--nid' => "$page, $old"]);
    $this->assertSame(["$page:en", "$page:fi", "$old:en"], array_keys($this->rows()));
    $database->truncate(DistrictGuessRepository::TABLE)->execute();

    $this->runCommand(['--langcode' => 'fi']);
    $this->assertSame(["$page:fi"], array_keys($this->rows()));
    $database->truncate(DistrictGuessRepository::TABLE)->execute();

    $this->runCommand(['--since' => '2020-01-01']);
    $this->assertSame(["$page:en", "$page:fi", "$article:en"], array_keys($this->rows()));
    $database->truncate(DistrictGuessRepository::TABLE)->execute();

    $tester = $this->runCommand(['--bundle' => 'page', '--limit' => '2']);
    $this->assertStringContainsString('2 translations marked', $tester->getDisplay());
    $this->assertSame(["$page:en", "$page:fi"], array_keys($this->rows()));
  }

  /**
   * An invalid date fails without marking anything.
   */
  public function testInvalidSince(): void {
    $tester = $this->runCommand(['--since' => 'not a date']);
    $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    $this->assertStringContainsString('Invalid date: not a date', $tester->getDisplay());
    $this->assertSame([], $this->rows());
  }

  /**
   * Forcing clears the text hash, so an unchanged text is guessed again.
   */
  public function testForce(): void {
    $page = (string) $this->page->id();
    $this->insertRow($page, 'en', GuessState::Ready, DistrictGuesser::VERSION);

    $this->runCommand(['--nid' => $page, '--langcode' => 'en']);
    $row = $this->rows()["$page:en"];
    $this->assertSame(GuessState::Pending->value, $row['state']);
    $this->assertSame('input-' . $page, $row['input_hash']);

    $this->runCommand(['--nid' => $page, '--langcode' => 'en', '--force' => TRUE]);
    $row = $this->rows()["$page:en"];
    $this->assertSame(GuessState::Pending->value, $row['state']);
    $this->assertNull($row['input_hash']);
  }

  /**
   * Only ready rows made with another or no version are marked as outdated.
   */
  public function testOutdated(): void {
    $this->insertStateRows();

    $tester = $this->runCommand(['--outdated' => TRUE, '--dry-run' => TRUE]);
    $this->assertStringContainsString('2 translations would be marked', $tester->getDisplay());
    $this->assertSame(['101:fi', '102:fi', '103:sv'], $this->keysIn(GuessState::Ready));

    $tester = $this->runCommand(['--outdated' => TRUE]);
    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertStringContainsString('2 translations marked', $tester->getDisplay());
    $this->assertSame(['101:fi'], $this->keysIn(GuessState::Ready));
    $this->assertSame(['102:fi', '103:sv', '106:fi'], $this->keysIn(GuessState::Pending));
    $this->assertSame(['104:fi', '105:sv'], $this->keysIn(GuessState::Failed));
    $this->assertSame(['107:fi'], $this->keysIn(GuessState::Processing));

    // The text has not changed, so the hash is kept unless forced.
    $rows = $this->rows();
    $this->assertSame('input-102', $rows['102:fi']['input_hash']);
    $this->assertSame(11, (int) $rows['102:fi']['district']);
  }

  /**
   * Forcing outdated rows clears their text hash.
   */
  public function testOutdatedForce(): void {
    $this->insertStateRows();

    $this->runCommand(['--outdated' => TRUE, '--force' => TRUE, '--langcode' => 'sv']);
    $rows = $this->rows();
    $this->assertSame(GuessState::Pending->value, $rows['103:sv']['state']);
    $this->assertNull($rows['103:sv']['input_hash']);
    $this->assertSame(GuessState::Ready->value, $rows['102:fi']['state']);
    $this->assertSame('input-102', $rows['102:fi']['input_hash']);
  }

  /**
   * Failed rows are marked pending with their hashes cleared.
   */
  public function testFailed(): void {
    $this->insertStateRows();

    $tester = $this->runCommand(['--failed' => TRUE, '--limit' => '1']);
    $this->assertStringContainsString('1 translations marked', $tester->getDisplay());
    $this->assertSame(['104:fi', '106:fi'], $this->keysIn(GuessState::Pending));

    $tester = $this->runCommand(['--failed' => TRUE]);
    $this->assertSame(Command::SUCCESS, $tester->getStatusCode());
    $this->assertStringContainsString('1 translations marked', $tester->getDisplay());
    $this->assertSame(['104:fi', '105:sv', '106:fi'], $this->keysIn(GuessState::Pending));
    $this->assertSame(['101:fi', '102:fi', '103:sv'], $this->keysIn(GuessState::Ready));

    $rows = $this->rows();
    foreach (['104:fi', '105:sv'] as $key) {
      $this->assertSame(0, (int) $rows[$key]['attempts']);
      $this->assertNull($rows[$key]['input_hash']);
      $this->assertNull($rows[$key]['failed_hash']);
    }
    // Rows in other states keep their hashes.
    $this->assertSame('input-102', $rows['102:fi']['input_hash']);
  }

  /**
   * The outdated and failed options cannot be combined.
   */
  public function testOutdatedWithFailed(): void {
    $this->insertStateRows();
    $before = $this->rows();

    $tester = $this->runCommand(['--outdated' => TRUE, '--failed' => TRUE]);
    $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    $this->assertStringContainsString('Use --outdated and --failed separately.', $tester->getDisplay());
    $this->assertSame($before, $this->rows());
  }

  /**
   * The outdated and failed options cannot be combined with node filters.
   *
   * @param array<string, string|bool> $options
   *   The command options.
   */
  #[TestWith([['--failed' => TRUE, '--bundle' => 'page']])]
  #[TestWith([['--failed' => TRUE, '--nid' => '104']])]
  #[TestWith([['--outdated' => TRUE, '--since' => '2025-01-01']])]
  public function testStateWithNodeFilter(array $options): void {
    $this->insertStateRows();
    $before = $this->rows();

    $tester = $this->runCommand($options);
    $this->assertSame(Command::FAILURE, $tester->getStatusCode());
    $this->assertStringContainsString('--outdated and --failed cannot be combined with --bundle, --nid or --since.', $tester->getDisplay());
    $this->assertSame($before, $this->rows());
  }

}
