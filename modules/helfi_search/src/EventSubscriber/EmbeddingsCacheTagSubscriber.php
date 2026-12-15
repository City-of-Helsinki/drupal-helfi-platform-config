<?php

declare(strict_types=1);

namespace Drupal\helfi_search\EventSubscriber;

use Drupal\elasticsearch_connector\Event\BaseParamsEvent;
use Drupal\elasticsearch_connector\Event\DeleteParamsEvent;
use Drupal\elasticsearch_connector\Event\IndexParamsEvent;
use Drupal\helfi_api_base\Cache\CacheTagInvalidatorInterface;
use Drupal\helfi_platform_config\MultisiteContentId;
use Drupal\helfi_search\QueryBuilder;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Invalidates the cache tags of documents written to the embeddings index.
 */
final readonly class EmbeddingsCacheTagSubscriber implements EventSubscriberInterface {

  public function __construct(
    private CacheTagInvalidatorInterface $cacheTagInvalidator,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Must run after the item ids are prefixed, see
    // \Drupal\helfi_platform_config\EventSubscriber\ElasticsearchParamsSubscriber.
    return [
      IndexParamsEvent::class => ['invalidateCacheTags', 0],
      DeleteParamsEvent::class => ['invalidateCacheTags', 0],
    ];
  }

  /**
   * Invalidates the cache tags of the indexed and deleted documents.
   */
  public function invalidateCacheTags(BaseParamsEvent $event): void {
    $params = $event->getParams();

    if ($event->getIndexName() !== QueryBuilder::EMBEDDINGS_INDEX || empty($params['body'])) {
      return;
    }

    $tags = [];

    foreach ($params['body'] as $item) {
      foreach (['delete', 'index'] as $operation) {
        if (!empty($item[$operation]['_id'])) {
          $tags[] = MultisiteContentId::ENTITY_TYPE_ID . ':' . $item[$operation]['_id'];
        }
      }
    }

    if ($tags) {
      $this->cacheTagInvalidator->invalidateTags($tags);
    }
  }

}
