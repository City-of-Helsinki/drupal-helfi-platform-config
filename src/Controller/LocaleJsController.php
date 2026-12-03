<?php

declare(strict_types=1);

namespace Drupal\helfi_platform_config\Controller;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\State\StateInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Redirects missing JavaScript translation files to the current file.
 *
 * The locale module names the translation files by the hash of their content,
 * and deletes the previous file when the translations change. Cached pages
 * might still refer to the deleted file.
 *
 * @see _locale_rebuild_js()
 */
final class LocaleJsController implements ContainerInjectionInterface {

  use AutowireTrait;

  /**
   * The file name: the langcode, the hash and the extension.
   */
  public const string FILE_NAME_PATTERN = '[a-zA-Z0-9-]+_[a-zA-Z0-9_-]+\.js';

  public function __construct(
    private readonly StateInterface $state,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly FileUrlGeneratorInterface $fileUrlGenerator,
  ) {
  }

  /**
   * Redirects to the current translation file of the language.
   *
   * @param string $file_name
   *   The name of the missing file.
   *
   * @return \Drupal\Core\Routing\TrustedRedirectResponse
   *   The response.
   */
  public function deliver(string $file_name): TrustedRedirectResponse {
    // The langcodes don't contain underscores.
    [$langcode] = explode('_', $file_name, 2);

    $hashes = $this->state->get('locale.translation.javascript', []);
    if (empty($hashes[$langcode])) {
      throw new NotFoundHttpException();
    }
    $current = $langcode . '_' . $hashes[$langcode] . '.js';

    // The current file is missing too. Redirecting to it would loop.
    if ($current === $file_name) {
      throw new NotFoundHttpException();
    }
    $uri = 'assets://' . $this->configFactory->get('locale.settings')->get('javascript.directory') . '/' . $current;

    if (!file_exists($uri)) {
      throw new NotFoundHttpException();
    }
    $response = new TrustedRedirectResponse($this->fileUrlGenerator->generateString($uri));
    // The 'locale' tag is invalidated when the translations change.
    // @see \Drupal\locale\EventSubscriber\LocaleTranslationCacheTag
    $response->addCacheableDependency((new CacheableMetadata())
      ->addCacheTags(['locale', 'config:locale.settings']));

    return $response;
  }

}
