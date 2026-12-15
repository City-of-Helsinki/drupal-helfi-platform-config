<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Recommendations;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\helfi_platform_config\MultisiteContentId;
use Drupal\helfi_search\Recommendations\DTO\Recommendation;
use Elastic\Elasticsearch\Exception\ElasticsearchException;
use Elastic\Transport\Exception\TransportException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Renders the recommendations of an entity for the HTMX block.
 */
final readonly class RecommendationsController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * How long the recommendations are cached.
   */
  public const int MAX_AGE = 3600;

  /**
   * How long an empty result is cached.
   */
  public const int EMPTY_MAX_AGE = 300;

  public function __construct(
    private RecommendationFinder $finder,
    private RecommendationSettings $settings,
    private LanguageManagerInterface $languageManager,
    private AccountInterface $currentUser,
  ) {
  }

  /**
   * Builds the recommendations.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to find recommendations for.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function content(EntityInterface $entity): array {
    if (!$entity instanceof ContentEntityInterface) {
      throw new AccessDeniedHttpException();
    }

    $langcode = $this->languageManager
      ->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
      ->getId();

    if ($entity->hasTranslation($langcode)) {
      $entity = $entity->getTranslation($langcode);
    }

    if (!$this->settings->showBlock($entity)) {
      throw new AccessDeniedHttpException();
    }

    $cache = (new CacheableMetadata())
      ->addCacheContexts(['languages:language_content', 'url.path', 'user.permissions'])
      ->addCacheableDependency($entity)
      ->mergeCacheMaxAge(self::MAX_AGE);

    $build = [
      '#theme' => 'helfi_search_recommendations',
      '#rows' => [],
      '#entity_type' => $entity->bundle(),
    ];

    try {
      $recommendations = $this->finder->find($entity);
    }
    catch (ElasticsearchException | TransportException $e) {
      $cache->setCacheMaxAge(0);
      $recommendations = [];
    }

    foreach ($recommendations as $recommendation) {
      $build['#rows'][] = $this->buildRow($recommendation);

      // The recommended content can live on other instances.
      // \Drupal\helfi_platform_config\EventSubscriber\ElasticsearchParamsSubscriber
      // invalidates this tag on all instances when the document is reindexed
      // or deleted.
      if ($recommendation->id !== '') {
        $cache->addCacheTags([MultisiteContentId::ENTITY_TYPE_ID . ':' . $recommendation->id]);
      }
    }

    if (!$build['#rows']) {
      $cache->mergeCacheMaxAge(self::EMPTY_MAX_AGE);

      // Tell administrators why the block is empty.
      if ($this->currentUser->hasPermission('administer helfi_search')) {
        $build['#no_results_message'] = new TranslatableMarkup('No recommended content has been created for this page yet.', options: [
          'context' => 'Helfi search recommendations',
        ]);
      }
    }

    $cache->applyTo($build);

    return $build;
  }

  /**
   * Builds the template variables of a recommendation.
   *
   * @return array<string, mixed>
   *   The row.
   */
  private function buildRow(Recommendation $recommendation): array {
    $row = [
      'title' => $recommendation->title,
      'url' => $recommendation->url,
      // Templates show the publish date and a news label for dated rows.
      'published_at' => $this->settings->getBundle($recommendation->entityType, $recommendation->bundle)?->showPublishDate
        ? $recommendation->publishedAt
        : NULL,
    ];

    if ($recommendation->imageUrl) {
      $row['image'] = [
        '#theme' => 'imagecache_external_responsive',
        '#uri' => $recommendation->imageUrl,
        '#responsive_image_style_id' => 'card_teaser',
        '#alt' => '',
        '#attributes' => ['alt' => ''],
      ];
    }

    return $row;
  }

}
