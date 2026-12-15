<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Recommendations\DTO;

use Drupal\Component\Utility\UrlHelper;
use Drupal\helfi_api_base\Environment\Environment;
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
      publishedAt: self::toTimestamp($hit->string('published_at')),
      imageUrl: $imageUrl !== '' ? $imageUrl : NULL,
    );
  }

  /**
   * Whether the indexed URLs are relative to the instance.
   */
  public function hasRelativeUrls(): bool {
    return !UrlHelper::isExternal($this->url)
      || ($this->imageUrl && !UrlHelper::isExternal($this->imageUrl));
  }

  /**
   * Returns a copy with the URLs made absolute.
   *
   * @param \Drupal\helfi_api_base\Environment\Environment $environment
   *   The environment of the instance the recommendation comes from.
   *
   * @return self
   *   The recommendation with absolute URLs.
   */
  public function withAbsoluteUrls(Environment $environment): self {
    if (!$this->hasRelativeUrls()) {
      return $this;
    }

    return new self(
      id: $this->id,
      title: $this->title,
      url: self::absolute($environment->getBaseUrl(), $this->url),
      instance: $this->instance,
      entityType: $this->entityType,
      bundle: $this->bundle,
      score: $this->score,
      publishedAt: $this->publishedAt,
      // Used with imagecache external.
      imageUrl: $this->imageUrl ? self::absolute($environment->getInternalBaseUrl(), $this->imageUrl) : NULL,
    );
  }

  /**
   * Prefixes a relative URL with the base URL.
   */
  private static function absolute(string $base, string $url): string {
    return UrlHelper::isExternal($url)
      ? $url
      : rtrim($base, '/') . '/' . ltrim($url, '/');
  }

  /**
   * Converts an indexed date to a timestamp.
   */
  private static function toTimestamp(string $value): ?int {
    if ($value === '') {
      return NULL;
    }

    if (is_numeric($value)) {
      return (int) $value;
    }

    $timestamp = strtotime($value);

    return $timestamp !== FALSE ? $timestamp : NULL;
  }

}
