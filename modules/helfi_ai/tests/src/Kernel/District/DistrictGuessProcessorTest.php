<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Kernel\District;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\helfi_ai\District\DistrictGuesser;
use Drupal\helfi_ai\District\DistrictGuessIndexer;
use Drupal\helfi_ai\District\DistrictGuessItem;
use Drupal\helfi_ai\District\DistrictGuessProcessor;
use Drupal\helfi_ai\District\DistrictGuessRecord;
use Drupal\helfi_ai\District\DistrictGuessRepository;
use Drupal\helfi_ai\District\DistrictGuessScheduler;
use Drupal\helfi_ai\District\GuessState;
use Drupal\helfi_ai\Event\DistrictGuessInputEvent;
use Drupal\helfi_api_base\Environment\EnvironmentEnum;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\helfi_ai\Traits\TextServicesTestTrait;
use Drupal\Tests\helfi_api_base\Traits\EnvironmentResolverTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Tests processing a claimed district guess.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuessProcessor::class)]
#[UsesClass(DistrictGuessRepository::class)]
#[UsesClass(DistrictGuessScheduler::class)]
#[UsesClass(DistrictGuesser::class)]
#[UsesClass(DistrictGuessIndexer::class)]
#[RunTestsInSeparateProcesses]
class DistrictGuessProcessorTest extends EntityKernelTestBase {

  use EnvironmentResolverTrait;
  use TextServicesTestTrait;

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
   * The mocked current time.
   */
  private int $now = 1765000000;

  /**
   * The mocked Kartta WFS responses.
   */
  private MockHandler $wfsResponses;

  /**
   * Every request sent to Text Services, also when no response was queued.
   *
   * @var list<\Psr\Http\Message\RequestInterface>
   */
  private array $textServicesRequests = [];

  /**
   * Every request sent to Kartta, also when no response was queued.
   *
   * @var list<\Psr\Http\Message\RequestInterface>
   */
  private array $wfsRequests = [];

  /**
   * The translations the indexer was asked to refresh.
   *
   * @var list<string>
   */
  private array $refreshed = [];

  /**
   * The repository.
   */
  private DistrictGuessRepository $repository;

  /**
   * The processor under test.
   */
  private DistrictGuessProcessor $processor;

  /**
   * The owner of the test nodes.
   */
  private UserInterface $editor;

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
    $this->installConfig(['system', 'node', 'helfi_ai']);

    // Adding languages rebuilds the container, so the services are replaced
    // only after this.
    ConfigurableLanguage::createFromLangcode('fi')->save();
    ConfigurableLanguage::createFromLangcode('sv')->save();
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    $time = $this->createMock(TimeInterface::class);
    $time->method('getRequestTime')->willReturnCallback(fn (): int => $this->now);
    $time->method('getCurrentTime')->willReturnCallback(fn (): int => $this->now);
    $time->method('getRequestMicroTime')->willReturnCallback(fn (): float => (float) $this->now);
    $time->method('getCurrentMicroTime')->willReturnCallback(fn (): float => (float) $this->now);
    $this->container->set('datetime.time', $time);

    // The requests are recorded before they reach the mock handler, so a
    // request is seen even when no response was queued for it.
    $this->textServicesResponses = new MockHandler();
    $stack = HandlerStack::create($this->textServicesResponses);
    $stack->push(Middleware::tap(function (RequestInterface $request): void {
      $this->textServicesRequests[] = $request;
    }));
    $this->container->set('http_client', new Client(['handler' => $stack]));

    $this->wfsResponses = new MockHandler();
    $stack = HandlerStack::create($this->wfsResponses);
    $stack->push(Middleware::tap(function (RequestInterface $request): void {
      $this->wfsRequests[] = $request;
    }));
    $this->container->set('helfi_ai.kartta_http_client', new Client(['handler' => $stack]));

    // Records the refreshes. Replaced before the processor is created.
    $onRefresh = function (ContentEntityInterface $translation): void {
      $this->refreshed[] = sprintf('%s:%s:%s', $translation->getEntityTypeId(), $translation->id(), $translation->language()->getId());
    };
    $this->container->set(DistrictGuessIndexer::class, new class($this->container->get('entity_type.manager'), $onRefresh) extends DistrictGuessIndexer {

      /**
       * Constructs a new instance.
       *
       * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
       *   The entity type manager.
       * @param \Closure $onRefresh
       *   Called with each refreshed translation.
       */
      public function __construct(
        EntityTypeManagerInterface $entityTypeManager,
        private readonly \Closure $onRefresh,
      ) {
        parent::__construct($entityTypeManager);
      }

      /**
       * {@inheritdoc}
       */
      public function refresh(ContentEntityInterface $translation): void {
        ($this->onRefresh)($translation);
        parent::refresh($translation);
      }

    });

    $this->config('helfi_ai.settings')->set('text_services.api_key', 'test-key')->save();

    // Only content that anonymous users can view is guessed.
    $anonymous = Role::load(RoleInterface::ANONYMOUS_ID) ?? Role::create([
      'id' => RoleInterface::ANONYMOUS_ID,
      'label' => 'Anonymous',
    ]);
    $anonymous->grantPermission('access content')->save();

    $this->editor = $this->createUser(['bypass node access']);
    $this->repository = $this->container->get(DistrictGuessRepository::class);
    $this->processor = $this->container->get(DistrictGuessProcessor::class);
  }

  /**
   * Creates a published page in Finnish with a Swedish translation.
   *
   * Saving it marks both translations pending.
   *
   * @param string $title
   *   The Finnish title, which the test subscriber uses as the text.
   * @param string $svTitle
   *   The Swedish title.
   *
   * @return \Drupal\node\NodeInterface
   *   The saved node.
   */
  private function createPage(string $title = 'Vuosaaren uusi leikkipuisto', string $svTitle = 'Ny lekpark i Nordsjö'): NodeInterface {
    $node = Node::create([
      'type' => 'page',
      'title' => $title,
      'langcode' => 'fi',
      'status' => NodeInterface::PUBLISHED,
      'uid' => $this->editor->id(),
    ]);
    $node->addTranslation('sv', [
      'title' => $svTitle,
      'status' => NodeInterface::PUBLISHED,
      'uid' => $this->editor->id(),
    ]);
    $node->save();
    return $node;
  }

  /**
   * Claims the pending rows.
   *
   * @return array<string, \Drupal\helfi_ai\District\DistrictGuessItem>
   *   The claimed items, keyed by entity ID and language code.
   */
  private function claim(): array {
    $items = [];
    foreach ($this->repository->claim(50) as $item) {
      $items[$item->entityId . ':' . $item->langcode] = $item;
    }
    return $items;
  }

  /**
   * Claims and returns the item of one translation.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   * @param string $langcode
   *   The language code.
   *
   * @return \Drupal\helfi_ai\District\DistrictGuessItem
   *   The claimed item.
   */
  private function claimItem(NodeInterface $node, string $langcode = 'fi'): DistrictGuessItem {
    $items = $this->claim();
    $key = $node->id() . ':' . $langcode;
    $this->assertArrayHasKey($key, $items);
    return $items[$key];
  }

  /**
   * Loads the guess row of a node translation.
   *
   * @param \Drupal\node\NodeInterface|string $node
   *   The node or its ID.
   * @param string $langcode
   *   The language code.
   *
   * @return \Drupal\helfi_ai\District\DistrictGuessRecord|null
   *   The record, or NULL.
   */
  private function record(NodeInterface|string $node, string $langcode = 'fi'): ?DistrictGuessRecord {
    $id = $node instanceof NodeInterface ? (string) $node->id() : $node;
    return $this->repository->load('node', $id, $langcode);
  }

  /**
   * Builds a place-relevance response.
   *
   * @param float $relevance
   *   The probability.
   *
   * @return \Psr\Http\Message\ResponseInterface
   *   The response.
   */
  private function relevanceResponse(float $relevance): ResponseInterface {
    return new Response(200, [], (string) json_encode(['data' => ['place' => ['noul' => $relevance]]]));
  }

  /**
   * Builds a place-mentions response that names one district by number.
   *
   * @param string $district
   *   The district number.
   *
   * @return \Psr\Http\Message\ResponseInterface
   *   The response.
   */
  private function mentionsResponse(string $district): ResponseInterface {
    return new Response(200, [], (string) json_encode([
      'data' => [
        'mentions' => [
          [
            'text' => 'kaupunginosa ' . $district,
            'base_form' => $district,
            'type' => 'district_number',
            'number' => $district,
            'role' => 'subject',
          ],
        ],
      ],
    ]));
  }

  /**
   * Builds an error response of the API.
   *
   * @param int $status
   *   The HTTP status.
   *
   * @return \Psr\Http\Message\ResponseInterface
   *   The response.
   */
  private function errorResponse(int $status): ResponseInterface {
    return new Response($status, [], (string) json_encode(['error' => 'Test error']));
  }

  /**
   * Queues the API responses of a guess that finds one district.
   *
   * @param string $district
   *   The district number the place-mentions response names.
   */
  private function queueGuessResponses(string $district): void {
    $this->textServicesResponses->append($this->relevanceResponse(0.99), $this->mentionsResponse($district));
  }

  /**
   * Queues an error response from the API.
   *
   * @param int $status
   *   The HTTP status.
   */
  private function queueError(int $status): void {
    $this->textServicesResponses->append($this->errorResponse($status));
  }

  /**
   * Creates a mock handler step that simulates an editor saving meanwhile.
   *
   * The row is marked pending while the request is in flight, as a save of
   * the translation by an editor does.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   * @param \Psr\Http\Message\ResponseInterface $response
   *   The response returned after the save.
   *
   * @return \Closure
   *   The handler step.
   */
  private function editDuringRequest(NodeInterface $node, ResponseInterface $response): \Closure {
    return function () use ($node, $response): ResponseInterface {
      $this->repository->markPending('node', (string) $node->id(), 'fi');
      return $response;
    };
  }

  /**
   * Clears the recorded requests and refreshes.
   */
  private function resetRecorded(): void {
    $this->textServicesRequests = [];
    $this->wfsRequests = [];
    $this->refreshed = [];
  }

  /**
   * Asserts that no request was sent to Text Services or Kartta.
   */
  private function assertNoHttpRequest(): void {
    $this->assertSame([], $this->textServicesRequests, 'No request was sent to Text Services.');
    $this->assertNoWfsRequest();
  }

  /**
   * Asserts that no request was sent to Kartta.
   */
  private function assertNoWfsRequest(): void {
    $this->assertSame([], $this->wfsRequests, 'No request was sent to Kartta.');
  }

  /**
   * Gets the body of a recorded Text Services request.
   *
   * @param int $index
   *   The request index.
   *
   * @return string
   *   The body.
   */
  private function requestBody(int $index): string {
    $this->assertArrayHasKey($index, $this->textServicesRequests);
    return (string) $this->textServicesRequests[$index]->getBody();
  }

  /**
   * Tests that a guess is stored per translation without saving the node.
   */
  public function testStoresGuessPerTranslation(): void {
    $node = $this->createPage();
    $this->assertSame(GuessState::Pending, $this->record($node, 'fi')?->state);
    $this->assertSame(GuessState::Pending, $this->record($node, 'sv')?->state);

    // The editor has the node open while the guess is made.
    $editorCopy = Node::load($node->id());
    $this->assertInstanceOf(NodeInterface::class, $editorCopy);
    $changed = $editorCopy->getChangedTime();
    $revision = $editorCopy->getRevisionId();

    $this->now += 60;
    $items = $this->claim();
    $this->assertCount(2, $items);

    $this->queueGuessResponses('54');
    $this->processor->process($items[$node->id() . ':fi']);
    $this->assertStringContainsString('"content_language":"fi"', $this->requestBody(1));

    $this->queueGuessResponses('10');
    $this->processor->process($items[$node->id() . ':sv']);
    $this->assertStringContainsString('"content_language":"sv"', $this->requestBody(3));
    $this->assertCount(4, $this->textServicesRequests);
    $this->assertCount(0, $this->textServicesResponses);
    $this->assertNoWfsRequest();
    $this->assertSame(['node:' . $node->id() . ':fi', 'node:' . $node->id() . ':sv'], $this->refreshed);

    $fi = $this->record($node, 'fi');
    $this->assertSame(GuessState::Ready, $fi?->state);
    $this->assertSame(54, $fi->district);
    $this->assertSame(DistrictGuessScheduler::hash('Vuosaaren uusi leikkipuisto'), $fi->inputHash);
    $this->assertSame(DistrictGuesser::VERSION, $fi->version);
    $this->assertSame(0, $fi->attempts);
    $this->assertNull($fi->message);
    $sv = $this->record($node, 'sv');
    $this->assertSame(GuessState::Ready, $sv?->state);
    $this->assertSame(10, $sv->district);

    // The computed field shows the guesses; the node itself was not saved.
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $reloaded = $storage->loadUnchanged($node->id());
    $this->assertInstanceOf(NodeInterface::class, $reloaded);
    $this->assertSame(54, (int) $reloaded->getTranslation('fi')->get('district')->value);
    $this->assertSame(10, (int) $reloaded->getTranslation('sv')->get('district')->value);
    $this->assertSame($changed, $reloaded->getChangedTime());
    $this->assertSame($revision, $reloaded->getRevisionId());

    // The editor's copy can still be saved, and the change is guessed again.
    $this->now += 60;
    $editorCopy->setTitle('Vuosaaren leikkipuisto avataan');
    $this->assertCount(0, $editorCopy->validate());
    $editorCopy->save();
    $fi = $this->record($node, 'fi');
    $this->assertSame(GuessState::Pending, $fi?->state);
    // The last guess stays visible while the new one is pending.
    $this->assertSame(54, $fi->district);
    $this->assertSame(GuessState::Ready, $this->record($node, 'sv')?->state);
  }

  /**
   * Tests that an item whose row was marked pending again is dropped.
   */
  public function testOutdatedItemIsDropped(): void {
    $node = $this->createPage();
    $item = $this->claimItem($node);
    $this->repository->markPending('node', (string) $node->id(), 'fi');

    $this->processor->process($item);

    $this->assertNoHttpRequest();
    $this->assertSame([], $this->refreshed);
    $record = $this->record($node);
    $this->assertSame(GuessState::Pending, $record?->state);
    $this->assertNull($record->inputHash);
  }

  /**
   * Tests that an unchanged text is not guessed again.
   */
  public function testUnchangedTextIsNotGuessedAgain(): void {
    $node = $this->createPage();
    $this->queueGuessResponses('54');
    $this->processor->process($this->claimItem($node));
    $this->assertSame(GuessState::Ready, $this->record($node)?->state);
    $this->assertCount(2, $this->textServicesRequests);

    $this->resetRecorded();
    $this->now += 60;
    $this->repository->markPending('node', (string) $node->id(), 'fi');
    // A request would consume these responses.
    $this->queueGuessResponses('55');
    $this->processor->process($this->claimItem($node));

    $this->assertNoHttpRequest();
    $this->assertCount(2, $this->textServicesResponses);
    // The guess did not change, so nothing is refreshed.
    $this->assertSame([], $this->refreshed);
    $record = $this->record($node);
    $this->assertSame(GuessState::Ready, $record?->state);
    $this->assertSame(54, $record->district);
  }

  /**
   * Tests that a guess with a new version is made again for the same text.
   */
  public function testOutdatedVersionIsGuessedAgain(): void {
    $node = $this->createPage();
    $this->queueGuessResponses('54');
    $this->processor->process($this->claimItem($node));
    $this->container->get('database')->update(DistrictGuessRepository::TABLE)
      ->fields(['version' => 'old'])
      ->execute();

    $this->resetRecorded();
    $this->now += 60;
    $this->repository->markPending('node', (string) $node->id(), 'fi');
    $this->queueGuessResponses('55');
    $this->processor->process($this->claimItem($node));

    $this->assertCount(2, $this->textServicesRequests);
    $this->assertCount(0, $this->textServicesResponses);
    $record = $this->record($node);
    $this->assertSame(GuessState::Ready, $record?->state);
    $this->assertSame(55, $record->district);
    $this->assertSame(DistrictGuesser::VERSION, $record->version);
  }

  /**
   * Tests that a text that failed permanently is not sent again.
   */
  public function testSameFailedTextStaysFailed(): void {
    $node = $this->createPage();
    $this->queueError(400);
    $this->processor->process($this->claimItem($node));
    $this->assertSame(GuessState::Failed, $this->record($node)?->state);
    $this->assertCount(1, $this->textServicesRequests);

    $this->resetRecorded();
    $this->now += 60;
    $this->repository->markPending('node', (string) $node->id(), 'fi');
    // A request would consume these responses.
    $this->queueGuessResponses('54');
    $this->processor->process($this->claimItem($node));

    $this->assertNoHttpRequest();
    $this->assertCount(2, $this->textServicesResponses);
    $record = $this->record($node);
    $this->assertSame(GuessState::Failed, $record?->state);
    $this->assertSame(DistrictGuessScheduler::hash('Vuosaaren uusi leikkipuisto'), $record->failedHash);
    $this->assertStringContainsString('HTTP 400', (string) $record->message);
    $this->assertNull($record->district);
  }

  /**
   * Tests that a missing API key suspends the queue without a request.
   */
  public function testMissingApiKeySuspends(): void {
    $this->config('helfi_ai.settings')->set('text_services.api_key', '')->save();
    $node = $this->createPage();
    $item = $this->claimItem($node);

    try {
      $this->processor->process($item);
      $this->fail('No SuspendQueueException was thrown.');
    }
    catch (SuspendQueueException) {
    }

    $this->assertNoHttpRequest();
    $record = $this->record($node);
    $this->assertSame(GuessState::Processing, $record?->state);
    $this->assertSame(0, $record->attempts);

    // The same item is guessed once the key is set.
    $this->config('helfi_ai.settings')->set('text_services.api_key', 'test-key')->save();
    $this->queueGuessResponses('54');
    $this->processor->process($item);

    $record = $this->record($node);
    $this->assertSame(GuessState::Ready, $record?->state);
    $this->assertSame(54, $record->district);
    $this->assertSame(0, $record->attempts);
  }

  /**
   * Tests that an authentication error suspends the queue.
   *
   * @param int $status
   *   The HTTP status.
   */
  #[TestWith([401])]
  #[TestWith([403])]
  public function testAuthenticationErrorSuspends(int $status): void {
    $node = $this->createPage();
    $item = $this->claimItem($node);
    $this->queueError($status);

    try {
      $this->processor->process($item);
      $this->fail('No SuspendQueueException was thrown.');
    }
    catch (SuspendQueueException $e) {
      $this->assertStringContainsString("HTTP $status", $e->getMessage());
    }

    $this->assertCount(1, $this->textServicesRequests);
    $record = $this->record($node);
    $this->assertSame(GuessState::Pending, $record?->state);
    $this->assertSame(0, $record->attempts);
    $this->assertNull($record->message);

    // The suspended item is outdated, and the row is claimed again at once.
    $this->resetRecorded();
    $this->processor->process($item);
    $this->assertNoHttpRequest();
    $this->queueGuessResponses('54');
    $this->processor->process($this->claimItem($node));

    $record = $this->record($node);
    $this->assertSame(GuessState::Ready, $record?->state);
    $this->assertSame(54, $record->district);
    $this->assertSame(0, $record->attempts);
  }

  /**
   * Tests that an authentication error does not count an earlier failure.
   */
  public function testAuthenticationErrorKeepsAttempts(): void {
    $node = $this->createPage();
    $this->queueError(502);
    $this->processor->process($this->claimItem($node));
    $this->assertSame(1, $this->record($node)?->attempts);

    $this->now += 86400;
    $this->queueError(401);
    try {
      $this->processor->process($this->claimItem($node));
      $this->fail('No SuspendQueueException was thrown.');
    }
    catch (SuspendQueueException) {
    }

    $record = $this->record($node);
    $this->assertSame(GuessState::Pending, $record?->state);
    $this->assertSame(1, $record->attempts);
    $this->assertStringContainsString('HTTP 502', (string) $record->message);
  }

  /**
   * Tests that transient errors are retried until the attempts run out.
   *
   * @param int $status
   *   The HTTP status.
   */
  #[TestWith([502])]
  #[TestWith([429])]
  #[TestWith([408])]
  public function testTransientErrorIsRetried(int $status): void {
    $node = $this->createPage();

    for ($attempt = 1; $attempt < DistrictGuessRepository::MAX_ATTEMPTS; $attempt++) {
      $this->queueError($status);
      $this->processor->process($this->claimItem($node));

      $record = $this->record($node);
      $this->assertSame(GuessState::Pending, $record?->state);
      $this->assertSame($attempt, $record->attempts);
      $this->assertNull($record->failedHash);
      $this->assertStringContainsString("HTTP $status", (string) $record->message);

      // The back-off keeps the row from being claimed right away.
      $this->assertSame([], $this->claim());
      $this->now += 86400;
    }

    $this->queueError($status);
    $this->processor->process($this->claimItem($node));

    $this->assertCount(DistrictGuessRepository::MAX_ATTEMPTS, $this->textServicesRequests);
    $this->assertCount(0, $this->textServicesResponses);
    $this->assertSame([], $this->refreshed);
    $record = $this->record($node);
    $this->assertSame(GuessState::Failed, $record?->state);
    $this->assertSame(DistrictGuessScheduler::hash('Vuosaaren uusi leikkipuisto'), $record->failedHash);
    $this->assertStringContainsString("HTTP $status", (string) $record->message);
    $this->assertSame([], $this->claim());
  }

  /**
   * Tests that a connection error or an invalid response is retried.
   *
   * These throw a TextServicesException without an HTTP status.
   *
   * @param string $case
   *   The kind of failure.
   * @param string $message
   *   Part of the expected error message.
   */
  #[TestWith(['connect', 'Connection refused'])]
  #[TestWith(['no-relevance', 'Invalid place-relevance response'])]
  #[TestWith(['not-json', 'Invalid response from Helfi Text Services'])]
  #[TestWith(['no-mentions', 'Invalid place-mentions response'])]
  public function testErrorWithoutStatusIsRetried(string $case, string $message): void {
    $node = $this->createPage();
    $responses = match ($case) {
      'connect' => [new ConnectException('Connection refused', new Request('POST', 'https://example.com'))],
      'no-relevance' => [new Response(200, [], (string) json_encode(['data' => ['place' => []]]))],
      'not-json' => [new Response(200, [], 'Bad gateway')],
      'no-mentions' => [$this->relevanceResponse(0.99), new Response(200, [], (string) json_encode(['data' => []]))],
      default => throw new \LogicException('Unknown case.'),
    };
    $this->textServicesResponses->append(...$responses);

    $this->processor->process($this->claimItem($node));

    $this->assertCount(count($responses), $this->textServicesRequests);
    $this->assertCount(0, $this->textServicesResponses);
    $this->assertSame([], $this->refreshed);
    $record = $this->record($node);
    $this->assertSame(GuessState::Pending, $record?->state);
    $this->assertSame(1, $record->attempts);
    $this->assertNull($record->failedHash);
    $this->assertNull($record->inputHash);
    $this->assertStringContainsString('TextServicesException', (string) $record->message);
    $this->assertStringContainsString($message, (string) $record->message);

    // The retry after the back-off succeeds and clears the failure.
    // A claim made in the same second as a change is one or two seconds
    // ahead of the clock, so the failure is recorded slightly later.
    $this->now += DistrictGuessRepository::RETRY_DELAY + 5;
    $this->queueGuessResponses('54');
    $this->processor->process($this->claimItem($node));

    $record = $this->record($node);
    $this->assertSame(GuessState::Ready, $record?->state);
    $this->assertSame(54, $record->district);
    $this->assertSame(0, $record->attempts);
    $this->assertNull($record->message);
  }

  /**
   * Tests that a client error that does not depend on the text is retried.
   *
   * @param int $status
   *   The HTTP status.
   */
  #[TestWith([404])]
  #[TestWith([405])]
  #[TestWith([410])]
  public function testEndpointErrorIsRetried(int $status): void {
    $node = $this->createPage();
    $this->queueError($status);

    $this->processor->process($this->claimItem($node));

    $record = $this->record($node);
    $this->assertSame(GuessState::Pending, $record?->state);
    $this->assertSame(1, $record->attempts);
    $this->assertNull($record->failedHash);
    $this->assertStringContainsString("HTTP $status", (string) $record->message);

    // The retry after the back-off succeeds.
    $this->now += DistrictGuessRepository::RETRY_DELAY + 5;
    $this->queueGuessResponses('54');
    $this->processor->process($this->claimItem($node));
    $this->assertSame(54, $this->record($node)?->district);
  }

  /**
   * Tests that a request the API refuses for its text fails at once.
   *
   * @param int $status
   *   The HTTP status.
   */
  #[TestWith([400])]
  #[TestWith([413])]
  #[TestWith([422])]
  public function testClientErrorFailsImmediately(int $status): void {
    $node = $this->createPage();
    $this->queueError($status);

    $this->processor->process($this->claimItem($node));

    $this->assertCount(1, $this->textServicesRequests);
    $record = $this->record($node);
    $this->assertSame(GuessState::Failed, $record?->state);
    $this->assertSame(1, $record->attempts);
    $this->assertSame(DistrictGuessScheduler::hash('Vuosaaren uusi leikkipuisto'), $record->failedHash);
    $this->assertStringContainsString('TextServicesException', (string) $record->message);
    $this->assertNull($record->district);
  }

  /**
   * Tests that an edit made while the guess is running wins.
   */
  public function testEditDuringGuessWins(): void {
    $node = $this->createPage();
    $this->queueGuessResponses('54');
    $this->processor->process($this->claimItem($node));
    $oldHash = DistrictGuessScheduler::hash('Vuosaaren uusi leikkipuisto');
    $this->assertSame($oldHash, $this->record($node)?->inputHash);

    // Everything happens within the same second, so each claim is only one
    // more than the previous change.
    $node->setTitle('Kallion uusi kirjasto')->save();
    $this->assertSame(GuessState::Pending, $this->record($node)?->state);
    $this->resetRecorded();
    $item = $this->claimItem($node);
    $this->textServicesResponses->append(
      $this->relevanceResponse(0.99),
      $this->editDuringRequest($node, $this->mentionsResponse('11')),
    );

    $this->processor->process($item);

    $this->assertCount(2, $this->textServicesRequests);
    $this->assertSame([], $this->refreshed);
    $record = $this->record($node);
    $this->assertSame(GuessState::Pending, $record?->state);
    $this->assertSame(54, $record->district);
    $this->assertSame($oldHash, $record->inputHash);
    $this->assertSame(0, $record->attempts);

    // The next claim guesses the current text.
    $this->queueGuessResponses('11');
    $this->processor->process($this->claimItem($node));

    $record = $this->record($node);
    $this->assertSame(GuessState::Ready, $record?->state);
    $this->assertSame(11, $record->district);
    $this->assertSame(DistrictGuessScheduler::hash('Kallion uusi kirjasto'), $record->inputHash);
    $this->assertSame(['node:' . $node->id() . ':fi'], $this->refreshed);
  }

  /**
   * Tests that an edit made while a guess is failing wins.
   *
   * Neither a retry nor a permanent failure is recorded for the old text.
   *
   * @param int $status
   *   The HTTP status of the failure.
   * @param int $earlierFailures
   *   The failed attempts before the one that races the edit.
   */
  #[TestWith([502, 0])]
  #[TestWith([502, DistrictGuessRepository::MAX_ATTEMPTS - 1])]
  #[TestWith([400, 0])]
  public function testEditDuringFailureWins(int $status, int $earlierFailures): void {
    $node = $this->createPage();
    for ($attempt = 1; $attempt <= $earlierFailures; $attempt++) {
      $this->queueError(502);
      $this->processor->process($this->claimItem($node));
      $this->assertSame($attempt, $this->record($node)?->attempts);
      $this->now += 86400;
    }
    $this->resetRecorded();

    $this->textServicesResponses->append($this->editDuringRequest($node, $this->errorResponse($status)));
    $this->processor->process($this->claimItem($node));

    $this->assertCount(1, $this->textServicesRequests);
    $this->assertCount(0, $this->textServicesResponses);
    $record = $this->record($node);
    $this->assertSame(GuessState::Pending, $record?->state);
    $this->assertSame(0, $record->attempts);
    $this->assertNull($record->failedHash);
    $this->assertNull($record->district);
    if ($earlierFailures === 0) {
      $this->assertNull($record->message);
    }

    // The edit is claimed right away, without a back-off.
    $this->assertArrayHasKey($node->id() . ':fi', $this->claim());
  }

  /**
   * Tests that a guess that drops below the threshold clears the district.
   */
  public function testIrrelevantTextClearsDistrict(): void {
    $node = $this->createPage();
    $this->queueGuessResponses('54');
    $this->processor->process($this->claimItem($node));
    $this->assertSame(54, $this->record($node)?->district);

    $this->now += 60;
    $node->setTitle('Kaupungin talousarvio')->save();
    $this->resetRecorded();
    $this->textServicesResponses->append($this->relevanceResponse(0.1));
    $this->processor->process($this->claimItem($node));

    // Only place-relevance is called below the threshold.
    $this->assertCount(1, $this->textServicesRequests);
    $this->assertStringContainsString('place-relevance', (string) $this->textServicesRequests[0]->getUri());
    $this->assertNoWfsRequest();
    $record = $this->record($node);
    $this->assertSame(GuessState::Ready, $record?->state);
    $this->assertNull($record->district);
    $this->assertSame(DistrictGuessScheduler::hash('Kaupungin talousarvio'), $record->inputHash);
    $data = $this->container->get('database')->select(DistrictGuessRepository::TABLE, 'g')
      ->fields('g', ['data'])
      ->condition('entity_id', $node->id())
      ->condition('langcode', 'fi')
      ->execute()
      ?->fetchField();
    $this->assertSame(0.1, json_decode((string) $data, TRUE)['relevance'] ?? NULL);
    $this->assertSame(['node:' . $node->id() . ':fi'], $this->refreshed);

    $reloaded = $this->container->get('entity_type.manager')->getStorage('node')->load($node->id());
    $this->assertInstanceOf(NodeInterface::class, $reloaded);
    $this->assertTrue($reloaded->getTranslation('fi')->get('district')->isEmpty());
  }

  /**
   * Tests that a stale reclaim and one more failure fail the row for good.
   */
  public function testStaleReclaimThenFailureFails(): void {
    $node = $this->createPage();
    for ($attempt = 1; $attempt <= DistrictGuessRepository::MAX_ATTEMPTS - 2; $attempt++) {
      $this->queueError(502);
      $this->processor->process($this->claimItem($node));
      $this->now += 86400;
    }
    $this->assertSame(DistrictGuessRepository::MAX_ATTEMPTS - 2, $this->record($node)?->attempts);

    // The runner crashes after starting the guess.
    $crashed = $this->repository->begin($this->claimItem($node));
    $this->assertNotNull($crashed);
    // The renewed claim may be a second ahead of the clock.
    $this->now += DistrictGuessRepository::STALE_WINDOW + 60;
    $item = $this->claimItem($node);
    $record = $this->record($node);
    $this->assertSame(GuessState::Processing, $record?->state);
    $this->assertSame(DistrictGuessRepository::MAX_ATTEMPTS - 1, $record->attempts);

    // The crashed item is outdated now.
    $this->resetRecorded();
    $this->processor->process($crashed);
    $this->assertNoHttpRequest();

    $this->queueError(502);
    $this->processor->process($item);

    $this->assertCount(1, $this->textServicesRequests);
    $record = $this->record($node);
    $this->assertSame(GuessState::Failed, $record?->state);
    $this->assertSame(DistrictGuessScheduler::hash('Vuosaaren uusi leikkipuisto'), $record->failedHash);
    $this->assertStringContainsString('HTTP 502', (string) $record->message);
    $this->assertSame([], $this->claim());
  }

  /**
   * Tests that a failing subscriber counts attempts and fails in the end.
   */
  public function testSubscriberErrorIsCounted(): void {
    $node = $this->createPage();
    $this->container->get('state')->set('helfi_ai_district_test.throw', TRUE);

    for ($attempt = 1; $attempt < DistrictGuessRepository::MAX_ATTEMPTS; $attempt++) {
      $this->processor->process($this->claimItem($node));

      $record = $this->record($node);
      $this->assertSame(GuessState::Pending, $record?->state);
      $this->assertSame($attempt, $record->attempts);
      $this->assertStringContainsString('Test subscriber failure', (string) $record->message);
      $this->now += 86400;
    }
    $this->processor->process($this->claimItem($node));

    $this->assertNoHttpRequest();
    $record = $this->record($node);
    $this->assertSame(GuessState::Failed, $record?->state);
    $this->assertStringContainsString('RuntimeException: Test subscriber failure', (string) $record->message);
    // The text was never built, so no text is marked failed.
    $this->assertNull($record->failedHash);
  }

  /**
   * Tests that the row of a deleted entity or translation is removed.
   */
  public function testMissingEntityRemovesRow(): void {
    $node = $this->createPage();
    $this->repository->markPending('node', '999', 'fi');
    $this->repository->markPending('node', (string) $node->id(), 'de');
    $items = $this->claim();
    $this->assertArrayHasKey('999:fi', $items);
    $this->assertArrayHasKey($node->id() . ':de', $items);

    $this->processor->process($items['999:fi']);
    $this->processor->process($items[$node->id() . ':de']);

    $this->assertNoHttpRequest();
    $this->assertSame([], $this->refreshed);
    $this->assertNull($this->record('999'));
    $this->assertNull($this->record($node, 'de'));
    $this->assertNotNull($this->record($node, 'fi'));
  }

  /**
   * Tests that unpublishing a node clears its guess and keeps the row.
   */
  public function testUnpublishedNodeClearsGuess(): void {
    $node = $this->createPage();
    $this->queueGuessResponses('54');
    $this->processor->process($this->claimItem($node));
    $this->assertSame(54, $this->record($node)?->district);

    $this->now += 60;
    $node->setUnpublished()->save();
    $this->assertSame(GuessState::Pending, $this->record($node)?->state);
    $this->resetRecorded();

    $this->processor->process($this->claimItem($node));

    $this->assertNoHttpRequest();
    $record = $this->record($node);
    $this->assertSame(GuessState::Ready, $record?->state);
    $this->assertNull($record->district);
    $this->assertNull($record->inputHash);
    $this->assertSame(DistrictGuesser::VERSION, $record->version);
    $this->assertSame(0, $record->attempts);
    $this->assertSame(['node:' . $node->id() . ':fi'], $this->refreshed);

    // Saving again without changes does not mark it again.
    $this->now += 60;
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $unchanged = $storage->loadUnchanged($node->id());
    $this->assertInstanceOf(NodeInterface::class, $unchanged);
    $unchanged->save();
    $this->assertSame(GuessState::Ready, $this->record($node)?->state);
    $this->assertSame([], $this->claim());

    // Publishing it again guesses it.
    $unchanged->setPublished()->save();
    $this->queueGuessResponses('54');
    $this->processor->process($this->claimItem($node));
    $this->assertSame(54, $this->record($node)?->district);
  }

  /**
   * Tests that content anonymous users cannot view is never sent.
   *
   * The test subscriber sets the text of unpublished nodes too.
   *
   * @param string $case
   *   Why anonymous users cannot view the node.
   */
  #[TestWith(['unpublished'])]
  #[TestWith(['no permission'])]
  public function testNoViewAccessSendsNothing(string $case): void {
    $this->container->get('state')->set('helfi_ai_district_test.unpublished', TRUE);
    $node = $this->createPage();
    if ($case === 'unpublished') {
      $node->setUnpublished()->save();
    }
    else {
      Role::load(RoleInterface::ANONYMOUS_ID)?->revokePermission('access content')->save();
    }
    $this->container->get('state')->delete('helfi_ai_district_test.account');

    $this->processor->process($this->claimItem($node));

    $this->assertNoHttpRequest();
    $this->assertNull($this->container->get('state')->get('helfi_ai_district_test.account'), 'The subscribers were not run.');
    $record = $this->record($node);
    $this->assertSame(GuessState::Ready, $record?->state);
    $this->assertNull($record->district);
  }

  /**
   * Tests that clearing an unwanted guess loses to an edit made meanwhile.
   */
  public function testEditDuringSkipWins(): void {
    $node = $this->createPage();
    $item = $this->claimItem($node);
    // Runs after the test subscriber, while the text is built: the node is
    // not wanted, and an editor saves it meanwhile.
    $this->container->get('event_dispatcher')->addListener(DistrictGuessInputEvent::class, function (DistrictGuessInputEvent $event) use ($node): void {
      $event->setText(NULL);
      $this->repository->markPending('node', (string) $node->id(), 'fi');
    }, -10);

    $this->processor->process($item);

    $this->assertNoHttpRequest();
    $this->assertSame([], $this->refreshed);
    $this->assertSame(GuessState::Pending, $this->record($node)?->state);
  }

  /**
   * Tests that the text is built as the anonymous user.
   */
  public function testTextIsBuiltAsAnonymous(): void {
    $node = $this->createPage();
    $this->container->get('current_user')->setAccount($this->editor);
    $this->container->get('state')->delete('helfi_ai_district_test.account');
    $this->queueGuessResponses('54');

    $this->processor->process($this->claimItem($node));

    $this->assertSame(0, $this->container->get('state')->get('helfi_ai_district_test.account'));
    $this->assertSame((int) $this->editor->id(), (int) $this->container->get('current_user')->id());
    $this->assertSame(GuessState::Ready, $this->record($node)?->state);
  }

  /**
   * Tests that a long-lived runner guesses from the stored title.
   *
   * The node is changed behind the runner's back, as another process would.
   */
  public function testUsesCurrentContent(): void {
    $node = $this->createPage();
    $item = $this->claimItem($node);
    $this->assertSame('Vuosaaren uusi leikkipuisto', Node::load($node->id())?->label());

    $this->container->get('database')->update('node_field_data')
      ->fields(['title' => 'Kallion uusi kirjasto'])
      ->condition('nid', $node->id())
      ->condition('langcode', 'fi')
      ->execute();
    // Another process clears the shared cache, not the runner's own.
    $this->container->get('cache.entity')->deleteAll();
    $cached = Node::load($node->id());
    $this->assertInstanceOf(NodeInterface::class, $cached);
    $this->assertSame('Vuosaaren uusi leikkipuisto', $cached->label());

    $this->queueGuessResponses('11');
    $this->processor->process($item);

    $body = $this->requestBody(0);
    $this->assertStringContainsString('Kallion uusi kirjasto', $body);
    $this->assertStringNotContainsString('Vuosaaren', $body);
    $this->assertSame(DistrictGuessScheduler::hash('Kallion uusi kirjasto'), $this->record($node)?->inputHash);
  }

  /**
   * Tests that access results cached earlier in the runner are not reused.
   */
  public function testAccessIsCheckedAgain(): void {
    $this->container->get('state')->set('helfi_ai_district_test.unpublished', TRUE);
    $node = $this->createPage();
    $item = $this->claimItem($node);
    $this->assertTrue($node->getTranslation('fi')->access('view', new AnonymousUserSession()));

    $this->container->get('database')->update('node_field_data')
      ->fields(['status' => NodeInterface::NOT_PUBLISHED])
      ->condition('nid', $node->id())
      ->condition('langcode', 'fi')
      ->execute();
    $this->container->get('cache.entity')->deleteAll();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $unpublished = $storage->loadUnchanged($node->id());
    $this->assertInstanceOf(NodeInterface::class, $unpublished);
    $this->assertFalse($unpublished->getTranslation('fi')->isPublished());
    // The access result of the published node is still cached.
    $this->assertTrue($unpublished->getTranslation('fi')->access('view', new AnonymousUserSession()));

    $this->processor->process($item);

    $this->assertNoHttpRequest();
    $record = $this->record($node);
    $this->assertSame(GuessState::Ready, $record?->state);
    $this->assertNull($record->inputHash);
    $this->assertSame(['node:' . $node->id() . ':fi'], $this->refreshed);
  }

}
