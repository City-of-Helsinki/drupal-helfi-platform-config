<?php

declare(strict_types=1);

namespace Drupal\helfi_platform_config;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\DestructableInterface;
use Drupal\Core\State\StateInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Provides the asset content.
 */
final class RemoteAsset implements DestructableInterface {

  public const string CSS_URL = 'https://hds.hel.fi/fonts/fonts.css';
  public const string CACHE_TAG = 'helfi_platform_config:remote_asset';
  private const string STATE_KEY = 'helfi_platform_config.remote_asset';
  private const int REFRESH_INTERVAL = 3600;
  private const int TIMEOUT = 5;

  /**
   * Whether to fetch the asset content after the response is sent.
   */
  private bool $fetchOnDestruct = FALSE;

  public function __construct(
    private readonly ClientInterface $httpClient,
    private readonly StateInterface $state,
    private readonly TimeInterface $time,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    #[Autowire(service: 'logger.channel.helfi_platform_config')]
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Get the asset content.
   *
   * @return string|null
   *   Returns the asset content or NULL when it is not available.
   */
  public function getContent(): ?string {
    $stored = $this->state->get(self::STATE_KEY);
    $content = $stored['content'] ?? NULL;

    $lastChecked = $stored['last_checked'] ?? 0;
    $nextCheck = $lastChecked + self::REFRESH_INTERVAL;
    $now = $this->time->getRequestTime();

    // Mark outdated content to be refreshed once the page is sent.
    if ($now > $nextCheck) {
      $this->fetchOnDestruct = TRUE;
    }

    return $content;
  }

  /**
   * {@inheritdoc}
   */
  public function destruct(): void {
    if ($this->fetchOnDestruct) {
      $this->fetchOnDestruct = FALSE;
      $this->refresh();
    }
  }

  /**
   * Mark the stored content as outdated.
   */
  public function markOutdated(): void {
    $stored = $this->state->get(self::STATE_KEY);

    if ($stored === NULL) {
      return;
    }

    $stored['last_checked'] = 0;
    $this->state->set(self::STATE_KEY, $stored);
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
   * @return string|null
   *   Returns the stored contents.
   */
  public function refresh(): ?string {
    $stored = $this->state->get(self::STATE_KEY) ?? [];
    $content = $stored['content'] ?? NULL;
    $etag = $stored['etag'] ?? NULL;

    // Get the stylesheet only when it's changed.
    $headers = [];
    if ($content && $etag) {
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

          if ($fetched !== $content) {
            $content = $fetched;
            $this->cacheTagsInvalidator->invalidateTags([self::CACHE_TAG]);
          }
        }
      }
    }
    catch (GuzzleException $e) {
      $this->logger->error('Failed to fetch @url: @message', [
        '@url' => self::CSS_URL,
        '@message' => $e->getMessage(),
      ]);
    }

    // Keep the previous content when the fetch fails.
    $this->state->set(self::STATE_KEY, [
      'content' => $content,
      'etag' => $etag,
      'last_checked' => $this->time->getRequestTime(),
    ]);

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
