<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_platform_config\Kernel\Controller;

use Drupal\Core\Cache\CacheableResponseInterface;
use Drupal\Core\StreamWrapper\LocalStream;
use Drupal\helfi_platform_config\Controller\LocaleJsController;
use Drupal\Tests\helfi_platform_config\Kernel\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Tests the fallback for missing JavaScript translation files.
 */
#[Group('helfi_platform_config')]
#[RunTestsInSeparateProcesses]
class LocaleJsControllerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'language',
    'locale',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(['locale']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Sets the current translation file of the language.
   *
   * @param string $langcode
   *   The langcode.
   * @param string $hash
   *   The hash.
   * @param bool $create
   *   Whether to create the file.
   */
  private function setCurrentFile(string $langcode, string $hash, bool $create = TRUE): void {
    $this->container->get('state')->set('locale.translation.javascript', [$langcode => $hash]);

    if ($create) {
      $directory = 'assets://languages';
      $fileSystem = $this->container->get('file_system');
      $fileSystem->prepareDirectory($directory, $fileSystem::CREATE_DIRECTORY);
      $fileSystem->saveData('window.drupalTranslations = {};', "$directory/{$langcode}_$hash.js");
    }
  }

  /**
   * Requests a translation file.
   *
   * @param string $fileName
   *   The file name.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The response.
   */
  private function request(string $fileName): Response {
    // The kernel tests store the files in a virtual file system, so call the
    // controller directly.
    $route = $this->container->get('router.route_provider')->getRouteByName('helfi_platform_config.locale_js');
    if (!preg_match($route->compile()->getRegex(), '/' . $this->getDirectoryPath() . '/languages/' . $fileName)) {
      return new Response('', 404);
    }
    try {
      return LocaleJsController::create($this->container)->deliver($fileName);
    }
    catch (NotFoundHttpException) {
      return new Response('', 404);
    }
  }

  /**
   * Gets the directory path of the assets.
   *
   * @return string
   *   The path.
   */
  private function getDirectoryPath(): string {
    $wrapper = $this->container->get('stream_wrapper_manager')->getViaScheme('assets');
    $this->assertInstanceOf(LocalStream::class, $wrapper);

    return $wrapper->getDirectoryPath();
  }

  /**
   * The route is in the translation files directory.
   */
  public function testRoute(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('helfi_platform_config.locale_js');

    $this->assertSame('/' . $this->getDirectoryPath() . '/languages/{file_name}', $route->getPath());
    $this->assertTrue($route->getDefault('_disable_route_normalizer'));
  }

  /**
   * Missing files redirect to the current file of the language.
   */
  public function testRedirectsToCurrentFile(): void {
    $this->setCurrentFile('fi', 'new-Hash_1');

    $response = $this->request('fi_old-Hash_2.js');

    $this->assertSame(302, $response->getStatusCode());
    $this->assertStringEndsWith('/languages/fi_new-Hash_1.js', (string) $response->headers->get('Location'));
    $this->assertInstanceOf(CacheableResponseInterface::class, $response);
    $this->assertContains('locale', $response->getCacheableMetadata()->getCacheTags());
  }

  /**
   * Nothing is redirected when the current file is missing.
   */
  public function testCurrentFileIsMissing(): void {
    $this->setCurrentFile('fi', 'new', FALSE);

    $this->assertSame(404, $this->request('fi_old.js')->getStatusCode());
    $this->assertSame(404, $this->request('fi_new.js')->getStatusCode());
  }

  /**
   * Nothing is redirected when the language has no translation file.
   */
  public function testUnknownLanguage(): void {
    $this->setCurrentFile('fi', 'new');

    $this->assertSame(404, $this->request('sv_old.js')->getStatusCode());
    $this->assertSame(404, $this->request('fi.js')->getStatusCode());
  }

}
