<?php

declare(strict_types=1);

namespace Drupal\helfi_etusivu_entities\Plugin\ExternalEntities\StorageClient;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Utility\Error;
use Drupal\external_entities\Entity\ExternalEntityInterface;
use Drupal\external_entities\Plugin\ExternalEntities\StorageClient\JsonApi;
use Drupal\helfi_api_base\Environment\Environment;
use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_api_base\Features\FeatureManagerInterface;
use Drupal\helfi_api_base\Language\DefaultLanguageResolver;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Query;
use GuzzleHttp\RequestOptions;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Base class for etusivu external entity storage client.
 */
abstract class EtusivuJsonApiEntityBase extends JsonApi {

  /**
   * The request timeout in seconds.
   */
  public const int TIMEOUT = 5;

  /**
   * How long failed requests are cached, in seconds.
   */
  public const int FAILURE_CACHE_TTL = 60;

  /**
   * Custom cache tag.
   *
   * @var string
   */
  public static string $customCacheTag = 'helfi_external_entity';

  /**
   * The active endpoint environment.
   *
   * @var \Drupal\helfi_api_base\Environment\Environment|null
   */
  private ?Environment $environment = NULL;

  /**
   * The HTTP client service.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  private ClientInterface $client;

  /**
   * The current language service.
   *
   * @var \Drupal\Core\Language\LanguageManagerInterface
   */
  protected LanguageManagerInterface $languageManager;

  /**
   * Cache service.
   */
  protected CacheBackendInterface $cache;

  /**
   * The time service.
   */
  protected TimeInterface $time;

  /**
   * Default language resolver.
   */
  protected DefaultLanguageResolver $defaultLanguageResolver;

  /**
   * The feature manager.
   */
  protected FeatureManagerInterface $featureManager;

  /**
   * {@inheritdoc}
   */
  public static function create(
    ContainerInterface $container,
    array $configuration,
    $plugin_id,
    $plugin_definition,
  ) : static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->client = $container->get(ClientInterface::class);
    $instance->languageManager = $container->get(LanguageManagerInterface::class);
    $instance->cache = $container->get('cache.default');
    $instance->time = $container->get(TimeInterface::class);
    $instance->defaultLanguageResolver = $container->get(DefaultLanguageResolver::class);
    $instance->featureManager = $container->get(FeatureManagerInterface::class);

    $environmentResolver = $container->get(EnvironmentResolverInterface::class);

    try {
      $instance->environment = $environmentResolver
        ->getEnvironment(Project::ETUSIVU, $environmentResolver->getActiveEnvironmentName());
    }
    catch (\InvalidArgumentException) {
    }

    $instance->logger = $container->get('logger.channel.helfi_etusivu_entities');

    return $instance;
  }

  /**
   * Checks whether the API responds or not.
   *
   * @return bool
   *   TRUE if API responds, FALSE if not.
   */
  public function ping(): bool {
    $uri = $this->getUri([], 'fi');

    try {
      $content = $this->client->request('GET', $uri, [
        RequestOptions::TIMEOUT => self::TIMEOUT,
      ]);
      $json = json_decode(
        json: $content->getBody()->getContents(),
        associative: TRUE,
        flags: JSON_THROW_ON_ERROR
      );
    }
    catch (GuzzleException | \JsonException) {
      return FALSE;
    }
    return !empty($json['meta']);
  }

  /**
   * Gets the API endpoint.
   *
   * @return string
   *   The API endpoint.
   */
  abstract protected function getApiEndpoint(): string;

  /**
   * {@inheritdoc}
   */
  public function loadMultiple(?array $ids = NULL) : array {
    $ids = $ids ?: [];

    $query = [
      'filter[id][operator]' => 'IN',
    ];

    foreach ($ids as $index => $id) {
      $query[sprintf('filter[id][value][%d]', $index)] = $id;
    }

    $data = $this->query($query);

    // The $ids are passed in correct order, but the external data is not
    // in same order. Sort data by given $ids.
    usort($data, function (array $a, array $b) use ($ids) {
      return array_search($a['id'], $ids) - array_search($b['id'], $ids);
    });

    return $data;
  }

  /**
   * {@inheritdoc}
   */
  public function save(ExternalEntityInterface $entity) : int {
    throw new EntityStorageException('::save() is not supported.');
  }

  /**
   * {@inheritdoc}
   */
  public function delete(ExternalEntityInterface $entity) : void {
    throw new EntityStorageException('::delete() is not supported.');
  }

  /**
   * Gets the URI for given langauge and query parameters.
   *
   * @param array $parameters
   *   The query parameters.
   * @param string $langcode
   *   The langcode.
   *
   * @return string
   *   The URI.
   */
  protected function getUri(array $parameters, string $langcode): string {
    return vsprintf('%s/jsonapi%s?%s', [
      $this->environment->getInternalAddress($langcode),
      $this->getApiEndpoint(),
      Query::build($parameters),
    ]);
  }

  /**
   * Creates a request against JSON:API.
   *
   * JSON:API responses are cached with custom cache tags to increase main
   * request performance. These caches are invalidated with pubsub service
   * whenever remote entities in etusivu instance are changed.
   *
   * @param array $parameters
   *   The query parameters.
   * @param string $langcode
   *   The langcode.
   *
   * @return array<mixed>
   *   An array of entities.
   *
   * @see \helfi_etusivu_invalidate_external_caches()
   */
  protected function request(array $parameters, string $langcode) : array {
    if ($this->defaultLanguageResolver->isAltLanguage($langcode)) {
      $langcode = $this->defaultLanguageResolver->getFallbackLanguage();
    }

    if (
      $this->featureManager->isEnabled(FeatureManagerInterface::USE_MOCK_RESPONSES) &&
      ($fixture = $this->getFixtureData($langcode)) !== NULL
    ) {
      return $fixture;
    }

    if (!$this->environment) {
      return [];
    }

    $uri = $this->getUri($parameters, $langcode);

    if ($cache = $this->cache->get($uri)) {
      return $cache->data;
    }

    try {
      $content = $this->client->request('GET', $uri, [
        RequestOptions::TIMEOUT => self::TIMEOUT,
      ]);
      $json = json_decode(
        json: $content->getBody()->getContents(),
        associative: TRUE,
        flags: JSON_THROW_ON_ERROR
      );
      $data = $json['data'];

      $this->cache->set($uri, $data, tags: [static::$customCacheTag]);

      return $data;
    }
    catch (RequestException | GuzzleException | \JsonException $e) {
      Error::logException($this->logger, $e);
      // Failed requests are cached as an empty result for a short time,
      // so an unavailable etusivu instance doesn't slow down every page
      // render.
      $this->cache->set($uri, [], $this->time->getRequestTime() + self::FAILURE_CACHE_TTL, [static::$customCacheTag]);
    }

    return [];
  }

  /**
   * Gets the fixture data for given language.
   *
   * @param string $langcode
   *   The langcode.
   *
   * @return array<mixed>|null
   *   An array of entities or NULL if the endpoint has no fixture.
   */
  protected function getFixtureData(string $langcode) : ?array {
    $fixture = sprintf('%s/../../../../fixtures/%s.json', __DIR__, str_replace('/', '-', ltrim($this->getApiEndpoint(), '/')));

    if (!file_exists($fixture)) {
      return NULL;
    }
    $json = json_decode((string) file_get_contents($fixture), TRUE);

    $data = [];
    foreach ($json['data'] ?? [] as $item) {
      if (($item['attributes']['langcode'] ?? NULL) === $langcode) {
        $data[] = $item;
      }
    }
    return $data;
  }

  /**
   * Get limits query.
   *
   * @param int|null $start
   *   The first item to return.
   * @param int|null $length
   *   The number of items to return.
   */
  protected function queryLimits(?int $start, ?int $length): array {
    $query = [];

    if ($start) {
      $query['page[offset]'] = $start;
    }

    if ($length) {
      $query['page[limit]'] = $length;
    }

    return $query;
  }

  /**
   * Get default langcode query.
   */
  protected function queryDefaultLangcode(): array {
    $language = $this->languageManager
      ->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
      ->getId();

    return [
      'filter[langcode]' => $language,
    ];
  }

}
