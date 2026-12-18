<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Recommendations\DTO;

use Drupal\helfi_search\Elasticsearch\Hit;

/**
 * A recommended document from the shared embeddings index.
 */
final readonly class Recommendation {

  public function __construct(
    public string $id,
    public string $title,
    public string $url,
    public string $instance,
    public string $entityType,
    public string $bundle,
    public float $score,
    public ?int $publishedAt = NULL,
    public ?string $imageUrl = NULL,
  ) {
  }

  /**
   * Builds the recommendation from an Elasticsearch hit.
   *
   * @param \Drupal\helfi_search\Elasticsearch\Hit $hit
   *   The hit.
   *
   * @throws \InvalidArgumentException
   *   The hit has no title, URL or instance.
   */
  public static function fromHit(Hit $hit): self {
    $title = $hit->string('label');
    $url = $hit->string('url');
    $instance = $hit->string('instance');

    if ($title === '' || $url === '' || $instance === '') {
      throw new \InvalidArgumentException('Missing properties');
    }

    $imageUrl = $hit->string('liftup_image_url');

    return new self(
      id: $hit->id(),
      title: $title,
      url: $url,
      instance: $instance,
      entityType: $hit->string('entity_type'),
      bundle: $hit->string('entity_bundle'),
      score: $hit->score(),
      publishedAt: $hit->timestamp('published_at'),
      imageUrl: $imageUrl !== '' ? $imageUrl : NULL,
    );
  }

}
