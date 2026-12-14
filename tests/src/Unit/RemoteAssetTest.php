<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_platform_config\Unit;

use Drupal\Core\Cache\Cache;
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
  private static function stylesheet(string $fileUrl, string $etag = self::ETAG): Response {
    return new Response(200, ['Content-Type' => 'text/css', 'ETag' => $etag], "/* Example. */\n" . self::css($fileUrl));
  }

  /**
   * Provides the cache tag without contexts or max age.
   */
  public function testProvidesCacheableMetadata(): void {
    $sut = $this->sut();
    $this->assertSame([RemoteAsset::CACHE_TAG], $sut->getCacheTags(), 'The cache tag is provided.');
    $this->assertSame([], $sut->getCacheContexts(), 'No cache contexts are provided.');
    $this->assertSame(Cache::PERMANENT, $sut->getCacheMaxAge(), 'The cache is permanent.');
  }

  /**
   * Returns the stored contents and file URL without fetching.
   *
   * @param array<string, mixed>|null $stored
   *   The stored state value.
   * @param string|null $fileUrl
   *   The expected file URL.
   */
  #[DataProvider('storedProvider')]
  public function testReturnsStoredContentWithoutFetching(?array $stored, ?string $fileUrl): void {
    $this->stored = $stored;
    $this->handler->append(self::stylesheet(self::NEW_FILE_URL));

    $sut = $this->sut();
    $this->assertSame($stored['content'] ?? NULL, $sut->getContent(), 'The stored contents are returned.');
    $this->assertSame($fileUrl, $sut->getPreloadUrl(), 'The stored file URL is returned.');
    $this->assertCount(1, $this->handler, 'No request is made.');
  }

  /**
   * Provides stored values.
   *
   * @return array<string, array{array<string, mixed>|null, string|null}>
   *   The test cases.
   */
  public static function storedProvider(): array {
    return [
      'stored' => [['content' => self::css(self::FILE_URL), 'etag' => self::ETAG], self::FILE_URL],
      'nothing stored' => [NULL, NULL],
    ];
  }

  /**
   * Refreshes the stored contents from the response.
   *
   * @param array<string, mixed>|null $stored
   *   The stored state value.
   * @param \GuzzleHttp\Psr7\Response $response
   *   The stylesheet response.
   * @param bool $force
   *   Whether the refresh is forced.
   * @param array<string, mixed> $expected
   *   The expected state value.
   * @param bool $written
   *   Whether the state is written.
   * @param bool $invalidated
   *   Whether the cache is invalidated.
   * @param bool $logged
   *   Whether an error is logged.
   */
  #[DataProvider('refreshProvider')]
  public function testRefresh(
    ?array $stored,
    Response $response,
    bool $force,
    array $expected,
    bool $written,
    bool $invalidated,
    bool $logged,
  ): void {
    $this->stored = $stored;
    $this->handler->append($response);
    $this->logger->error(Argument::cetera())->shouldBeCalledTimes($logged ? 1 : 0);

    // Capture the stored contents when the cache is invalidated.
    $storedOnInvalidate = NULL;
    $state = &$this->stored;
    $this->invalidator->invalidateTags([RemoteAsset::CACHE_TAG])
      ->shouldBeCalledTimes($invalidated ? 1 : 0)
      ->will(function () use (&$state, &$storedOnInvalidate): void {
        $storedOnInvalidate = $state['content'] ?? NULL;
      });

    $this->assertSame($expected['content'], $this->sut()->refresh($force), 'The stored contents are returned.');
    $this->assertSame($expected, $this->stored, 'The expected contents and ETag are stored.');
    $this->assertSame($written ? 1 : 0, $this->writes, 'The state is written only when expected.');

    $conditional = $stored !== NULL && !$force;
    $etag = $this->handler->getLastRequest()->getHeaderLine('If-None-Match');
    $this->assertSame($conditional ? self::ETAG : '', $etag, 'The stored ETag is sent only when expected.');

    if ($invalidated) {
      $this->assertSame($expected['content'], $storedOnInvalidate, 'The contents are stored before invalidating.');
    }
  }

  /**
   * Provides refresh cases.
   *
   * @return array<string, array<int, mixed>>
   *   The test cases.
   */
  public static function refreshProvider(): array {
    $stored = ['content' => self::css(self::FILE_URL), 'etag' => self::ETAG];
    $changed = ['content' => self::css(self::NEW_FILE_URL), 'etag' => self::NEW_ETAG];

    $cases = [
      'nothing stored' => [NULL, self::stylesheet(self::FILE_URL), FALSE, $stored, TRUE, TRUE, FALSE],
      'changed' => [$stored, self::stylesheet(self::NEW_FILE_URL, self::NEW_ETAG), FALSE, $changed, TRUE, TRUE, FALSE],
      'not modified' => [$stored, new Response(304), FALSE, $stored, FALSE, FALSE, FALSE],
      'fetch fails' => [$stored, new Response(500), FALSE, $stored, FALSE, FALSE, FALSE],
      'forced unchanged' => [$stored, self::stylesheet(self::FILE_URL), TRUE, $stored, TRUE, FALSE, FALSE],
    ];

    $invalid = [
      'no file URL' => 'body{color:red}',
      'relative file URL' => self::css('/delivery/abc123/def456.png'),
      'plain http' => self::css(str_replace('https://', 'http://', self::FILE_URL)),
      'other format' => self::css(substr(self::FILE_URL, 0, -1)),
      'markup' => self::css(self::FILE_URL) . '</style><script>alert(1)</script>',
    ];
    foreach ($invalid as $name => $css) {
      $response = new Response(200, ['Content-Type' => 'text/css'], $css);
      $cases['invalid ' . $name] = [$stored, $response, FALSE, $stored, FALSE, FALSE, TRUE];
    }

    return $cases;
  }

}
