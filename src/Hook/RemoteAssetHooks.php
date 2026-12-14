<?php

declare(strict_types=1);

namespace Drupal\helfi_platform_config\Hook;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Render\Markup;
use Drupal\helfi_platform_config\RemoteAsset;

/**
 * Remote asset hook implementations.
 */
final readonly class RemoteAssetHooks {

  public function __construct(
    private RemoteAsset $remoteAsset,
  ) {}

  /**
   * Implements hook_page_attachments().
   *
   * @param array $page
   *   The page render array.
   *
   * @phpstan-param array<string, mixed> $page
   */
  #[Hook('page_attachments')]
  public function pageAttachments(array &$page): void {
    CacheableMetadata::createFromRenderArray($page)
      ->addCacheableDependency($this->remoteAsset)
      ->applyTo($page);

    $content = $this->remoteAsset->getContent();
    $fileUrl = $this->remoteAsset->getPreloadUrl();
    if (!$content || !$fileUrl) {
      return;
    }

    $page['#attached']['html_head_link'][] = [
      [
        'rel' => 'preconnect',
        'href' => 'https://' . parse_url($fileUrl, PHP_URL_HOST),
        'crossorigin' => 'anonymous',
      ],
    ];
    $page['#attached']['html_head_link'][] = [
      [
        'rel' => 'preload',
        'href' => $fileUrl,
        'as' => 'font',
        'type' => 'font/woff2',
        'crossorigin' => 'anonymous',
      ],
    ];

    $page['#attached']['html_head'][] = [
      [
        '#type' => 'html_tag',
        '#tag' => 'style',
        '#value' => Markup::create($content),
      ],
      'helfi_platform_config_remote_asset',
    ];
  }

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->remoteAsset->refresh();
  }

  /**
   * Implements hook_cache_flush().
   */
  #[Hook('cache_flush')]
  public function cacheFlush(): void {
    $this->remoteAsset->refresh(TRUE);
  }

}
