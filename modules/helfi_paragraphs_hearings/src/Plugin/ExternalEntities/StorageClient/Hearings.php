<?php

declare(strict_types=1);

namespace Drupal\helfi_paragraphs_hearings\Plugin\ExternalEntities\StorageClient;

use Drupal\Core\Entity\EntityStorageException;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\external_entities\Attribute\StorageClient;
use Drupal\external_entities\Entity\ExternalEntityInterface;
use Drupal\external_entities\Plugin\ExternalEntities\StorageClient\RestClient;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\InvalidArgumentException;
use GuzzleHttp\Exception\RequestException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * External entity storage client for hearings.
 */
#[StorageClient(
  id: 'helfi_hearings',
  label: new TranslatableMarkup('Helfi: Hearings'),
  description: new TranslatableMarkup('Retrieves hearings from hearing api'),
)]
final class Hearings extends RestClient {

  public const string API_URL = 'https://kerrokantasi.api.hel.fi/v1/hearing/?';

  public const string HEARING_URL = 'https://kerrokantasi.hel.fi/';

  private const int API_LIMIT = 20;

  private const int UI_LIMIT = 3;

  /**
   * The current language service.
   */
  private LanguageManagerInterface $languageManager;

  /**
   * The HTTP client service.
   */
  private ClientInterface $client;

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
    $instance->languageManager = $container->get(LanguageManagerInterface::class);
    $instance->client = $container->get(ClientInterface::class);
    $instance->logger = $container->get('logger.channel.helfi_platform_config');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function loadMultiple(?array $ids = NULL) : array {
    return $this->query(['ids' => $ids]);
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
   * {@inheritdoc}
   */
  public function query(
    array $parameters = [],
    array $sorts = [],
    ?int $start = NULL,
    ?int $length = NULL,
    array &$unhandled_filters = [],
  ) : array {
    $langcode = $this->languageManager
      ->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
      ->getId();

    // We must fetch a bunch of hearings to make sure we have 3 for each
    // language (if possible).
    $query = http_build_query([
      'format' => 'json',
      'langcode' => $langcode,
      'open' => 'true',
      'limit' => self::API_LIMIT,
    ]);

    $url = sprintf('%s%s', self::API_URL, $query);
    try {
      $content = $this->client->request('GET', $url);
      $json = json_decode(
        json: $content->getBody()->getContents(),
        associative:TRUE,
        flags: JSON_THROW_ON_ERROR
      );

      if (empty($json['results'])) {
        return [];
      }
    }
    catch (RequestException | GuzzleException | InvalidArgumentException | \JsonException $e) {
      $this->logger->error('Hearings request failed with error: ' . $e->getMessage());
      return [];
    }

    $results = isset($parameters['ids']) ?
      array_filter($json['results'], fn ($item) => in_array($item['id'], $parameters['ids'])) :
      $json['results'];

    $data = [];
    foreach ($results as $hearing) {
      $existingTranslations = $this->getTranslationLanguages($hearing);
      if (!in_array($langcode, $existingTranslations)) {
        continue;
      }

      $item = $hearing;
      $item += [
        'main_image_url' => $hearing['main_image']['url'],
        'main_image' => Url::fromUri($hearing['main_image']['url']),
        'count' => $json['count'],
        'url' => sprintf('%s%s', self::HEARING_URL, $hearing['slug']),
        'langcode' => $langcode,
        'existing_translations' => implode(',', $existingTranslations),
      ];

      $item['title'] = $hearing['title'][$langcode] ?? '';
      $item['abstract'] = $hearing['abstract'][$langcode] ?? '';
      $item['main_image_caption'] = $hearing['main_image']['caption'][$langcode] ?? '';

      $data[] = $item;

      if (count($data) === self::UI_LIMIT) {
        break;
      }
    }

    return $data;
  }

  /**
   * Get all translations for hearing.
   *
   * @param array $hearing
   *   The hearing.
   *
   * @return string[]
   *   Translation language codes.
   */
  private static function getTranslationLanguages(array $hearing): array {
    return array_keys($hearing['title']);
  }

}
