<?php

declare(strict_types=1);

namespace Drupal\helfi_search\SimilarContent\DTO;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\helfi_search\Elasticsearch\Hit;

/**
 * A document from the shared embeddings index.
 *
 * @phpstan-type SimilarChunks array{before: string, match: string, after: string}
 * @phpstan-type SimilarMatch array{source: SimilarChunks, target: SimilarChunks}
 */
final readonly class SimilarDocument {

  /**
   * Constructs a new document.
   *
   * @param string $id
   *   The document ID.
   * @param string $label
   *   The page title.
   * @param string $url
   *   The page URL.
   * @param string $instance
   *   The instance the page belongs to.
   * @param string $entityType
   *   The entity type ID.
   * @param string $bundle
   *   The bundle.
   * @param int|null $published
   *   The publishing timestamp.
   * @param int|null $changed
   *   The timestamp of the last change.
   * @param list<SimilarMatch> $matches
   *   Chunks of the compared page paired with the closest chunks of this
   *   document.
   */
  public function __construct(
    public string $id,
    public string $label,
    public string $url,
    public string $instance,
    public string $entityType = '',
    public string $bundle = '',
    public ?int $published = NULL,
    public ?int $changed = NULL,
    public array $matches = [],
  ) {
  }

  /**
   * Builds the document from an Elasticsearch hit.
   *
   * @param \Drupal\helfi_search\Elasticsearch\Hit $hit
   *   The hit.
   * @param list<SimilarMatch> $matches
   *   The matching chunks.
   */
  public static function fromHit(Hit $hit, array $matches = []): self {
    return new self(
      id: $hit->id(),
      label: $hit->string('label'),
      url: $hit->string('url'),
      instance: $hit->string('instance'),
      entityType: $hit->string('entity_type'),
      bundle: $hit->string('entity_bundle'),
      published: $hit->timestamp('published_at'),
      changed: $hit->timestamp('changed'),
      matches: $matches,
    );
  }

  /**
   * Builds the document from an entity of this site.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity.
   * @param string $instance
   *   The instance of this site.
   */
  public static function fromEntity(ContentEntityInterface $entity, string $instance): self {
    $published = $entity->hasField('published_at') ? $entity->get('published_at')->value : NULL;

    return new self(
      id: $entity->getEntityTypeId() . ':' . $entity->id(),
      label: (string) $entity->label(),
      url: $entity->hasLinkTemplate('canonical') ? $entity->toUrl()->toString() : '',
      instance: $instance,
      entityType: $entity->getEntityTypeId(),
      bundle: $entity->bundle(),
      published: Hit::toTimestamp($published),
      changed: $entity instanceof EntityChangedInterface ? $entity->getChangedTime() : NULL,
    );
  }

}
