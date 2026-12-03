<?php

declare(strict_types=1);

namespace Drupal\helfi_platform_config\Routing;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\StreamWrapper\LocalStream;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\helfi_platform_config\Controller\LocaleJsController;
use Symfony\Component\Routing\Route;

/**
 * Registers a route for missing JavaScript translation files.
 *
 * The web server serves the existing files and passes the missing ones to
 * Drupal.
 */
final class LocaleJsRoutes implements ContainerInjectionInterface {

  use AutowireTrait;

  public function __construct(
    private readonly StreamWrapperManagerInterface $streamWrapperManager,
    private readonly ConfigFactoryInterface $configFactory,
  ) {
  }

  /**
   * Returns the routes.
   *
   * @return \Symfony\Component\Routing\Route[]
   *   The routes.
   */
  public function routes(): array {
    $directory = $this->configFactory->get('locale.settings')->get('javascript.directory');

    // The locale module is not installed.
    if (!$directory) {
      return [];
    }
    $wrapper = $this->streamWrapperManager->getViaScheme('assets');
    assert($wrapper instanceof LocalStream);

    return [
      'helfi_platform_config.locale_js' => new Route(
        '/' . $wrapper->getDirectoryPath() . '/' . $directory . '/{file_name}',
        [
          '_controller' => LocaleJsController::class . '::deliver',
          // Don't redirect to the path with a language prefix.
          '_disable_route_normalizer' => TRUE,
        ],
        [
          '_access' => 'TRUE',
          'file_name' => LocaleJsController::FILE_NAME_PATTERN,
        ],
      ),
    ];
  }

}
