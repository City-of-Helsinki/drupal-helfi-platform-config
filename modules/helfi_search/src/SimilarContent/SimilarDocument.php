<?php

declare(strict_types=1);

namespace Drupal\helfi_search\SimilarContent;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;

/**
 * A document from the shared embeddings index.
 */
final readonly class SimilarDocument {

  /**
   * Constructs a new document.
   *
   * @param list<array{source: string, target: string}> $matches
   *   Snippets of the compared page paired with the closest snippets of this
   *   document.
   */
  public function __construct(
    public string $id,
    public string $label,
    public string $url,
    public string $instance,
    public string $markdown,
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
   * @param array<string, mixed> $hit
   *   The hit.
   * @param list<array{source: string, target: string}> $matches
   *   The matching snippets.
   */
  public static function fromHit(array $hit, array $matches = []): self {
    $source = is_array($hit['_source'] ?? NULL) ? $hit['_source'] : [];

    return new self(
      id: is_string($hit['_id'] ?? NULL) ? $hit['_id'] : '',
      label: self::firstString($source['label'] ?? NULL),
      url: self::firstString($source['url'] ?? NULL),
      instance: self::firstString($source['instance'] ?? NULL),
      markdown: self::firstString($source['markdown'] ?? NULL),
      entityType: self::firstString($source['entity_type'] ?? NULL),
      bundle: self::firstString($source['entity_bundle'] ?? NULL),
      published: self::timestamp($source['published_at'] ?? NULL),
      changed: self::timestamp($source['changed'] ?? NULL),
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
   * @param string $markdown
   *   The markdown of the entity.
   */
  public static function fromEntity(ContentEntityInterface $entity, string $instance, string $markdown): self {
    $published = $entity->hasField('published_at') ? $entity->get('published_at')->value : NULL;

    return new self(
      id: $entity->getEntityTypeId() . ':' . $entity->id(),
      label: (string) $entity->label(),
      url: $entity->hasLinkTemplate('canonical') ? $entity->toUrl()->toString() : '',
      instance: $instance,
      markdown: $markdown,
      entityType: $entity->getEntityTypeId(),
      bundle: $entity->bundle(),
      published: self::timestamp($published),
      changed: $entity instanceof EntityChangedInterface ? $entity->getChangedTime() : NULL,
    );
  }

  /**
   * Reads a Search API field value, which is stored as a list.
   */
  private static function firstString(mixed $value): string {
    if (is_array($value)) {
      $value = array_first($value);
    }

    return is_scalar($value) ? (string) $value : '';
  }

  /**
   * Reads a date as a timestamp.
   */
  private static function timestamp(mixed $value): ?int {
    if (is_array($value)) {
      $value = array_first($value);
    }

    if (is_numeric($value)) {
      return (int) $value;
    }

    if (is_string($value) && ($time = strtotime($value)) !== FALSE) {
      return $time;
    }

    return NULL;
  }

}
