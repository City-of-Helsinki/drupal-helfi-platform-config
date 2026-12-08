<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_platform_config\Unit;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\State\StateInterface;
use Drupal\helfi_platform_config\RemoteAsset;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Psr\Log\LoggerInterface;

/**
 * Unit tests for the remote asset service.
 */
#[CoversClass(RemoteAsset::class)]
#[Group('helfi_platform_config')]
class RemoteAssetTest extends UnitTestCase {

  use ProphecyTrait;

  private const int REQUEST_TIME = 1700000000;
  private const string STATE_KEY = 'helfi_platform_config.remote_asset';
  private const string FILE_URL = 'https://www.test.hel.ninja/abc123/def456.woff2';
  private const string NEW_FILE_URL = 'https://www.test.hel.ninja/abc123/ghi789.woff2';
  private const string ETAG = '"v1"';
  private const string NEW_ETAG = '"v2"';

  /**
   * The stored state value.
   *
   * @var array<string, mixed>|null
   */
  private ?array $stored = NULL;

  /**
   * The mock HTTP handler.
   */
  private MockHandler $handler;

  /**
   * The cache tags invalidator prophecy.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\Core\Cache\CacheTagsInvalidatorInterface>
   */
  private ObjectProphecy $invalidator;

  /**
   * The logger prophecy.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Psr\Log\LoggerInterface>
   */
  private ObjectProphecy $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->stored = NULL;
    $this->handler = new MockHandler();
    $this->invalidator = $this->prophesize(CacheTagsInvalidatorInterface::class);
    $this->logger = $this->prophesize(LoggerInterface::class);
  }

  /**
   * Build the SUT.
   */
  private function sut(): RemoteAsset {
    $stored = &$this->stored;
    $state = $this->prophesize(StateInterface::class);
    $state->get(self::STATE_KEY)->will(function () use (&$stored) {
      return $stored;
    });
    $state->set(self::STATE_KEY, Argument::any())->will(function (array $args) use (&$stored): void {
      $stored = $args[1];
    });

    $time = $this->prophesize(TimeInterface::class);
    $time->getRequestTime()->willReturn(self::REQUEST_TIME);

    return new RemoteAsset(
      new Client(['handler' => HandlerStack::create($this->handler)]),
      $state->reveal(),
      $time->reveal(),
      $this->invalidator->reveal(),
      $this->logger->reveal(),
    );
  }

  /**
   * Build the stylesheet contents with the given file URL.
   */
  private static function css(string $fileUrl): string {
    return "body{background:url('$fileUrl');}";
  }

  /**
   * Build a stylesheet response with a comment and the given file URL.
   */
  private function stylesheet(string $fileUrl, string $etag = self::ETAG): Response {
    return new Response(200, ['Content-Type' => 'text/css', 'ETag' => $etag], "/* Example. */\n" . self::css($fileUrl));
  }

  /**
   * Fetches and stores the contents after the response when nothing is stored.
   */
  public function testFetchesAndStoresContentAfterResponseWhenNothingIsStored(): void {
    $this->handler->append($this->stylesheet(self::FILE_URL));
    $this->invalidator->invalidateTags([RemoteAsset::CACHE_TAG])->shouldBeCalledOnce();

    $sut = $this->sut();
    $this->assertNull($sut->getContent(), 'No content is returned.');
    $this->assertCount(1, $this->handler, 'No request is made before the response.');

    $sut->destruct();
    $this->assertCount(0, $this->handler, 'A request is made after the response.');
    $expected = [
      'content' => self::css(self::FILE_URL),
      'etag' => self::ETAG,
      'last_checked' => self::REQUEST_TIME,
    ];
    $this->assertSame($expected, $this->stored, 'The contents are stored without comments.');
    $this->assertFalse($this->handler->getLastRequest()->hasHeader('If-None-Match'), 'The request is not conditional.');
  }

  /**
   * Returns fresh stored contents without fetching.
   */
  public function testReturnsStoredContentWithoutFetching(): void {
    $this->stored = ['content' => self::css(self::FILE_URL), 'last_checked' => self::REQUEST_TIME];
    $this->handler->append($this->stylesheet(self::NEW_FILE_URL));

    $sut = $this->sut();
    $this->assertSame(self::css(self::FILE_URL), $sut->getContent(), 'The stored contents are returned.');
    $sut->destruct();
    $this->assertCount(1, $this->handler, 'No request is made.');
  }

  /**
   * Returns the file URL from the stored contents for preloading.
   */
  public function testReturnsPreloadUrlFromStoredContent(): void {
    $this->stored = ['content' => self::css(self::FILE_URL), 'last_checked' => 0];

    $this->assertSame(self::FILE_URL, $this->sut()->getPreloadUrl(), 'The file URL is returned.');
  }

  /**
   * Does not fetch again right after a failed fetch.
   */
  public function testDoesNotRefetchAfterFailedFetch(): void {
    $this->stored = ['content' => NULL, 'last_checked' => self::REQUEST_TIME];
    $this->handler->append($this->stylesheet(self::FILE_URL));

    $sut = $this->sut();
    $this->assertNull($sut->getContent(), 'No content is returned.');
    $this->assertNull($sut->getPreloadUrl(), 'No file URL is returned.');
    $sut->destruct();
    $this->assertCount(1, $this->handler, 'No request is made.');
  }

  /**
   * Keeps the previous contents when the fetch fails.
   */
  public function testKeepsPreviousContentWhenFetchFails(): void {
    $this->stored = ['content' => self::css(self::FILE_URL), 'etag' => self::ETAG, 'last_checked' => 0];
    $this->handler->append(new Response(500));
    $this->logger->error(Argument::cetera())->shouldBeCalledOnce();
    $this->invalidator->invalidateTags(Argument::any())->shouldNotBeCalled();

    $this->assertSame(self::css(self::FILE_URL), $this->sut()->refresh(), 'The previous contents are returned.');
    $expected = [
      'content' => self::css(self::FILE_URL),
      'etag' => self::ETAG,
      'last_checked' => self::REQUEST_TIME,
    ];
    $this->assertSame($expected, $this->stored, 'The previous contents are stored with a new check time.');
  }

  /**
   * Keeps the contents when the stylesheet is not modified.
   */
  public function testKeepsContentWhenNotModified(): void {
    $this->stored = ['content' => self::css(self::FILE_URL), 'etag' => self::ETAG, 'last_checked' => 0];
    $this->handler->append(new Response(304));
    $this->invalidator->invalidateTags(Argument::any())->shouldNotBeCalled();

    $this->assertSame(self::css(self::FILE_URL), $this->sut()->refresh(), 'The stored contents are returned.');
    $this->assertSame(self::ETAG, $this->handler->getLastRequest()->getHeaderLine('If-None-Match'), 'The stored ETag is sent.');
    $expected = [
      'content' => self::css(self::FILE_URL),
      'etag' => self::ETAG,
      'last_checked' => self::REQUEST_TIME,
    ];
    $this->assertSame($expected, $this->stored, 'The contents are stored with a new check time.');
  }

  /**
   * Rejects stylesheets that are not valid.
   */
  #[DataProvider('invalidContentProvider')]
  public function testRejectsInvalidContent(string $css): void {
    $this->stored = ['content' => self::css(self::FILE_URL), 'last_checked' => 0];
    $this->handler->append(new Response(200, ['Content-Type' => 'text/css'], $css));
    $this->logger->error(Argument::cetera())->shouldBeCalledOnce();
    $this->invalidator->invalidateTags(Argument::any())->shouldNotBeCalled();

    $this->assertSame(self::css(self::FILE_URL), $this->sut()->refresh(), 'The previous contents are kept.');
  }

  /**
   * Provides stylesheets that are not valid.
   *
   * @return array<string, array{string}>
   *   The test cases.
   */
  public static function invalidContentProvider(): array {
    return [
      'no file URL' => ['body{color:red}'],
      'relative file URL' => [self::css('/delivery/abc123/def456.png')],
      'plain http' => [self::css(str_replace('https://', 'http://', self::FILE_URL))],
      'other format' => [self::css(substr(self::FILE_URL, 0, -1))],
      'markup' => [self::css(self::FILE_URL) . '</style><script>alert(1)</script>'],
    ];
  }

  /**
   * Invalidates the cache only when the contents change.
   */
  public function testInvalidatesCacheOnlyWhenContentChanges(): void {
    $this->stored = ['content' => self::css(self::FILE_URL), 'last_checked' => 0];
    $this->handler->append($this->stylesheet(self::FILE_URL), $this->stylesheet(self::NEW_FILE_URL, self::NEW_ETAG));
    $this->invalidator->invalidateTags([RemoteAsset::CACHE_TAG])->shouldBeCalledOnce();

    $sut = $this->sut();
    $this->assertSame(self::css(self::FILE_URL), $sut->refresh(), 'The unchanged contents are returned.');
    $this->assertSame(self::css(self::NEW_FILE_URL), $sut->refresh(), 'The changed contents are returned.');
  }

  /**
   * Fetches after the response only when the contents are missing or outdated.
   *
   * @param array<string, mixed>|null $stored
   *   The stored state value.
   * @param bool $expected
   *   Whether a request is expected.
   */
  #[DataProvider('outdatedProvider')]
  public function testFetchesOnlyWhenOutdated(?array $stored, bool $expected): void {
    $this->stored = $stored;
    $this->handler->append($this->stylesheet(self::FILE_URL));

    $sut = $this->sut();
    $sut->getContent();
    $sut->destruct();

    $this->assertCount($expected ? 0 : 1, $this->handler, $expected ? 'A request is made.' : 'No request is made.');
  }

  /**
   * Provides stored values for the outdated check.
   *
   * @return array<string, array{array<string, mixed>|null, bool}>
   *   The test cases.
   */
  public static function outdatedProvider(): array {
    return [
      'nothing stored' => [NULL, TRUE],
      'failed fetch retried' => [
        [
          'content' => NULL,
          'etag' => NULL,
          'last_checked' => self::REQUEST_TIME - 3601,
        ],
        TRUE,
      ],
      'failed fetch recent' => [
        [
          'content' => NULL,
          'etag' => NULL,
          'last_checked' => self::REQUEST_TIME - 1800,
        ],
        FALSE,
      ],
      'outdated' => [
        [
          'content' => self::css(self::FILE_URL),
          'etag' => self::ETAG,
          'last_checked' => self::REQUEST_TIME - 3601,
        ],
        TRUE,
      ],
      'fresh' => [
        [
          'content' => self::css(self::FILE_URL),
          'etag' => self::ETAG,
          'last_checked' => self::REQUEST_TIME - 1800,
        ],
        FALSE,
      ],
    ];
  }

  /**
   * Fetches after the next response when the contents are marked outdated.
   */
  public function testFetchesAfterMarkedOutdated(): void {
    $this->stored = ['content' => self::css(self::FILE_URL), 'etag' => self::ETAG, 'last_checked' => self::REQUEST_TIME];
    $this->handler->append($this->stylesheet(self::NEW_FILE_URL, self::NEW_ETAG));
    $this->invalidator->invalidateTags([RemoteAsset::CACHE_TAG])->shouldBeCalledOnce();

    $sut = $this->sut();
    $sut->markOutdated();
    $this->assertSame(self::css(self::FILE_URL), $sut->getContent(), 'The stored contents are returned.');
    $sut->destruct();

    $expected = [
      'content' => self::css(self::NEW_FILE_URL),
      'etag' => self::NEW_ETAG,
      'last_checked' => self::REQUEST_TIME,
    ];
    $this->assertSame($expected, $this->stored, 'The changed contents and ETag are stored.');
  }

  /**
   * Keeps nothing stored when marked outdated without contents.
   */
  public function testMarkOutdatedWithoutContent(): void {
    $this->sut()->markOutdated();

    $this->assertNull($this->stored, 'Nothing is stored.');
  }

}
