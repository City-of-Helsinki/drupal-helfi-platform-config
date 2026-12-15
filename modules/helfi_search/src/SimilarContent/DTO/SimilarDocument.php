<?php

declare(strict_types=1);

namespace Drupal\helfi_search\SimilarContent\DTO;

use Drupal\helfi_search\Elasticsearch\Hit;

/**
 * A document from the shared embeddings index.
 */
final readonly class SimilarDocument {

  public function __construct(
    public string $id,
    public string $label,
    public string $url,
    public string $instance,
    public string $markdown,
  ) {
  }

  /**
   * Builds the document from an Elasticsearch hit.
   *
   * @param \Drupal\helfi_search\Elasticsearch\Hit $hit
   *   The hit.
   */
  public static function fromHit(Hit $hit): self {
    return new self(
      id: $hit->id(),
      label: $hit->string('label'),
      url: $hit->string('url'),
      instance: $hit->string('instance'),
      markdown: $hit->string('markdown'),
    );
  }

}
