<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_platform_config\Unit;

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
   * The number of state writes.
   */
  private int $writes = 0;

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
    $this->writes = 0;
    $this->handler = new MockHandler();
    $this->invalidator = $this->prophesize(CacheTagsInvalidatorInterface::class);
    $this->logger = $this->prophesize(LoggerInterface::class);
  }

  /**
   * Build the SUT.
   */
  private function sut(): RemoteAsset {
    $stored = &$this->stored;
    $writes = &$this->writes;
    $state = $this->prophesize(StateInterface::class);
    $state->get(self::STATE_KEY)->will(function () use (&$stored) {
      return $stored;
    });
    $state->set(self::STATE_KEY, Argument::any())->will(function (array $args) use (&$stored, &$writes): void {
      $stored = $args[1];
      $writes++;
    });

    return new RemoteAsset(
      new Client(['handler' => HandlerStack::create($this->handler)]),
      $state->reveal(),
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
   * Fetches and stores the contents when nothing is stored.
   */
  public function testFetchesAndStoresContentWhenNothingIsStored(): void {
    $this->handler->append($this->stylesheet(self::FILE_URL));
    $this->invalidator->invalidateTags([RemoteAsset::CACHE_TAG])->shouldBeCalledOnce();

    $this->assertSame(self::css(self::FILE_URL), $this->sut()->refresh(), 'The contents are returned.');
    $expected = ['content' => self::css(self::FILE_URL), 'etag' => self::ETAG];
    $this->assertSame($expected, $this->stored, 'The contents are stored without comments.');
    $this->assertFalse($this->handler->getLastRequest()->hasHeader('If-None-Match'), 'The request is not conditional.');
  }

  /**
   * Returns the stored contents without fetching.
   */
  public function testReturnsStoredContentWithoutFetching(): void {
    $this->stored = ['content' => self::css(self::FILE_URL), 'etag' => self::ETAG];
    $this->handler->append($this->stylesheet(self::NEW_FILE_URL));

    $sut = $this->sut();
    $this->assertSame(self::css(self::FILE_URL), $sut->getContent(), 'The stored contents are returned.');
    $this->assertSame(self::FILE_URL, $sut->getPreloadUrl(), 'The file URL is returned.');
    $this->assertCount(1, $this->handler, 'No request is made.');
  }

  /**
   * Returns nothing when nothing is stored.
   */
  public function testReturnsNothingWhenNothingIsStored(): void {
    $sut = $this->sut();
    $this->assertNull($sut->getContent(), 'No content is returned.');
    $this->assertNull($sut->getPreloadUrl(), 'No file URL is returned.');
  }

  /**
   * Keeps the previous contents when the fetch fails.
   */
  public function testKeepsPreviousContentWhenFetchFails(): void {
    $this->stored = ['content' => self::css(self::FILE_URL), 'etag' => self::ETAG];
    $this->handler->append(new Response(500));
    $this->logger->error(Argument::cetera())->shouldBeCalledOnce();
    $this->invalidator->invalidateTags(Argument::any())->shouldNotBeCalled();

    $this->assertSame(self::css(self::FILE_URL), $this->sut()->refresh(), 'The previous contents are returned.');
    $expected = ['content' => self::css(self::FILE_URL), 'etag' => self::ETAG];
    $this->assertSame($expected, $this->stored, 'The previous contents are kept.');
    $this->assertSame(0, $this->writes, 'Nothing is written to state.');
  }

  /**
   * Keeps the contents when the stylesheet is not modified.
   */
  public function testKeepsContentWhenNotModified(): void {
    $this->stored = ['content' => self::css(self::FILE_URL), 'etag' => self::ETAG];
    $this->handler->append(new Response(304));
    $this->invalidator->invalidateTags(Argument::any())->shouldNotBeCalled();

    $this->assertSame(self::css(self::FILE_URL), $this->sut()->refresh(), 'The stored contents are returned.');
    $this->assertSame(self::ETAG, $this->handler->getLastRequest()->getHeaderLine('If-None-Match'), 'The stored ETag is sent.');
    $expected = ['content' => self::css(self::FILE_URL), 'etag' => self::ETAG];
    $this->assertSame($expected, $this->stored, 'The contents are kept.');
    $this->assertSame(0, $this->writes, 'Nothing is written to state.');
  }

  /**
   * Fetches and stores the stylesheet when forced.
   */
  public function testFetchesAndStoresWhenForced(): void {
    $this->stored = ['content' => self::css(self::FILE_URL), 'etag' => self::ETAG];
    $this->handler->append($this->stylesheet(self::FILE_URL));
    $this->invalidator->invalidateTags(Argument::any())->shouldNotBeCalled();

    $this->assertSame(self::css(self::FILE_URL), $this->sut()->refresh(TRUE), 'The contents are returned.');
    $this->assertFalse($this->handler->getLastRequest()->hasHeader('If-None-Match'), 'The request is not conditional.');
    $this->assertSame(1, $this->writes, 'The contents are written to state.');
  }

  /**
   * Rejects stylesheets that are not valid.
   */
  #[DataProvider('invalidContentProvider')]
  public function testRejectsInvalidContent(string $css): void {
    $this->stored = ['content' => self::css(self::FILE_URL)];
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
    $this->stored = ['content' => self::css(self::FILE_URL)];
    $this->handler->append($this->stylesheet(self::FILE_URL), $this->stylesheet(self::NEW_FILE_URL, self::NEW_ETAG));
    $this->invalidator->invalidateTags([RemoteAsset::CACHE_TAG])->shouldBeCalledOnce();

    $sut = $this->sut();
    $this->assertSame(self::css(self::FILE_URL), $sut->refresh(), 'The unchanged contents are returned.');
    $this->assertSame(self::css(self::NEW_FILE_URL), $sut->refresh(), 'The changed contents are returned.');
  }

}
