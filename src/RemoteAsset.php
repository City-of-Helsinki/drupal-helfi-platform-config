<?php

declare(strict_types=1);

namespace Drupal\helfi_platform_config;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\State\StateInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Provides the asset content.
 */
final readonly class RemoteAsset implements CacheableDependencyInterface {

  public const string CSS_URL = 'https://hds.hel.fi/fonts/fonts.css';
  public const string CACHE_TAG = 'helfi_platform_config:remote_asset';
  private const string STATE_KEY = 'helfi_platform_config.remote_asset';
  private const int TIMEOUT = 5;

  public function __construct(
    private ClientInterface $httpClient,
    private StateInterface $state,
    private CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    #[Autowire(service: 'logger.channel.helfi_platform_config')]
    private LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return [self::CACHE_TAG];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    return Cache::PERMANENT;
  }

  /**
   * Get the asset content.
   *
   * @return string|null
   *   Returns the asset content or NULL when it is not available.
   */
  public function getContent(): ?string {
    return $this->state->get(self::STATE_KEY)['content'] ?? NULL;
  }

  /**
   * Get the URL of the file to preload.
   *
   * @return string|null
   *   Returns the file URL or NULL when it is not available.
   */
  public function getPreloadUrl(): ?string {
    $content = $this->getContent();

    return $content ? $this->parseFileUrl($content) : NULL;
  }

  /**
   * Fetch the stylesheet and store its contents.
   *
   * @param bool $force
   *   Fetch and store the stylesheet even when it has not changed.
   *
   * @return string|null
   *   Returns the stored contents.
   */
  public function refresh(bool $force = FALSE): ?string {
    $stored = $this->state->get(self::STATE_KEY) ?? [];
    $content = $stored['content'] ?? NULL;
    $etag = $stored['etag'] ?? NULL;

    // Get the stylesheet only when it's changed.
    $headers = [];
    if ($content && $etag && !$force) {
      $headers['If-None-Match'] = $etag;
    }

    try {
      $response = $this->httpClient->request('GET', self::CSS_URL, [
        'headers' => $headers,
        'timeout' => self::TIMEOUT,
        'connect_timeout' => self::TIMEOUT,
      ]);

      if ($response->getStatusCode() !== 304) {
        $fetched = $this->sanitize((string) $response->getBody());

        if ($fetched === NULL) {
          $this->logger->error('Required content not found in @url.', ['@url' => self::CSS_URL]);
        }
        else {
          $etag = $response->getHeaderLine('ETag') ?: NULL;
          $content = $fetched;
        }
      }
    }
    catch (GuzzleException) {
      // Keep the previous content when the fetch fails.
    }

    $updated = [
      'content' => $content,
      'etag' => $etag,
    ];

    // Skip storing unchanged content unless forced.
    if ($force || $updated !== $stored) {
      $this->state->set(self::STATE_KEY, $updated);
    }

    // Rebuild pages only when the content has changed.
    if ($content !== ($stored['content'] ?? NULL)) {
      $this->cacheTagsInvalidator->invalidateTags($this->getCacheTags());
    }

    return $content;
  }

  /**
   * Remove comments and reject stylesheets that are not safe to inline.
   *
   * @param string $css
   *   The stylesheet.
   *
   * @return string|null
   *   Returns the stylesheet or NULL when it is not valid.
   */
  private function sanitize(string $css): ?string {
    $css = trim((string) preg_replace('#/\*.*?\*/#s', '', $css));

    if (str_contains($css, '<') || $this->parseFileUrl($css) === NULL) {
      return NULL;
    }

    return $css;
  }

  /**
   * Parse the file URL from the stylesheet.
   *
   * @param string $css
   *   The stylesheet.
   *
   * @return string|null
   *   Returns the file URL or NULL.
   */
  private function parseFileUrl(string $css): ?string {
    $pattern = '#url\(\s*["\']?(https://[A-Za-z0-9.-]+/[A-Za-z0-9/._-]+\.woff2)["\']?\s*\)#';
    return preg_match($pattern, $css, $matches) ? $matches[1] : NULL;
  }

}
