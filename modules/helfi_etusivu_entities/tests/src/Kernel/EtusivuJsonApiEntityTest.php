<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_etusivu_entities\Kernel;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidator;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\helfi_etusivu_entities\Plugin\ExternalEntities\StorageClient\Surveys;
use Drupal\Tests\helfi_api_base\Traits\ApiTestTrait;
use Drupal\Tests\helfi_api_base\Traits\EnvironmentResolverTrait;
use Drupal\helfi_api_base\Environment\EnvironmentEnum;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\Tests\helfi_platform_config\Kernel\KernelTestBase;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests remote entity base classes.
 */
#[Group('helfi_platform_config')]
#[RunTestsInSeparateProcesses]
class EtusivuJsonApiEntityTest extends KernelTestBase {

  use EnvironmentResolverTrait;
  use ApiTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'user',
    'field',
    'text',
    'node',
    'language',
    'content_translation',
    'external_entities',
    'helfi_etusivu_entities',
    'path_alias',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('path_alias');
    $this->installConfig(['helfi_platform_config', 'helfi_etusivu_entities']);
    $this->setActiveProject(Project::ETUSIVU, EnvironmentEnum::Local);
  }

  /**
   * Make sure that cache is used.
   */
  public function testRequestCache(): void {
    $client = $this->setupMockHttpClient([
      new Response(body: file_get_contents(__DIR__ . "/../../fixtures/survey.json")),
      new Response(body: json_encode(['data' => []])),
    ]);
    $this->container->set('http_client', $client);

    $entityTypeManager = $this->container->get(EntityTypeManagerInterface::class);
    $storage = $entityTypeManager->getStorage('helfi_surveys');

    // Cache should be used on seconds request.
    $this->assertNotEmpty($storage->loadMultiple());
    $this->assertNotEmpty($storage->loadMultiple());

    /** @var \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cacheTagInvalidator */
    $cacheTagInvalidator = $this->container->get(CacheTagsInvalidatorInterface::class);
    $cacheTagInvalidator->invalidateTags([Surveys::$customCacheTag]);

    // Cache should not be used.
    $this->assertEmpty($storage->loadMultiple());
  }

  /**
   * Make sure that failed requests are cached for a short time.
   */
  public function testFailedRequestCache(): void {
    $now = 1000000;
    $time = $this->createStub(TimeInterface::class);
    $time->method('getRequestTime')->willReturnCallback(static function () use (&$now): int {
      return $now;
    });
    $this->container->set(TimeInterface::class, $time);

    $cache = new MemoryBackend($time);
    $this->container->set('cache.default', $cache);
    $cacheTagInvalidator = $this->container->get(CacheTagsInvalidatorInterface::class);
    $this->assertInstanceOf(CacheTagsInvalidator::class, $cacheTagInvalidator);
    $cacheTagInvalidator->addBin($cache);

    $survey = (string) file_get_contents(__DIR__ . '/../../fixtures/survey.json');
    $this->container->set('http_client', $this->setupMockHttpClient([
      new ConnectException('Timeout', new Request('GET', '/')),
      new Response(body: $survey),
      new Response(503),
      new Response(body: $survey),
      new Response(body: '<html>Not JSON</html>'),
      new Response(body: $survey),
    ]));

    $storage = $this->container->get(EntityTypeManagerInterface::class)
      ->getStorage('helfi_surveys');

    // The failure is cached, so the second load must not send a request.
    $this->assertEmpty($storage->loadMultiple());
    $this->assertEmpty($storage->loadMultiple());

    // The request is retried when the cached failure expires.
    $now += Surveys::FAILURE_CACHE_TTL + 1;
    $this->assertNotEmpty($storage->loadMultiple());

    // Error responses and invalid JSON are cached too. Invalidating the cache
    // tag clears a cached failure immediately.
    for ($i = 0; $i < 2; $i++) {
      $cacheTagInvalidator->invalidateTags([Surveys::$customCacheTag]);
      $this->assertEmpty($storage->loadMultiple());
      $this->assertEmpty($storage->loadMultiple());

      $cacheTagInvalidator->invalidateTags([Surveys::$customCacheTag]);
      $this->assertNotEmpty($storage->loadMultiple());
    }
  }

}
