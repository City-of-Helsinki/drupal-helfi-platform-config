<?php

declare(strict_types=1);

namespace Drupal\helfi_platform_config\Hook;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Hook\Order\Order;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Url;
use Drupal\helfi_api_base\Language\DefaultLanguageResolverInterface;

/**
 * Language switcher hook implementations.
 */
final readonly class LanguageSwitcherHooks {

  public function __construct(
    private RouteMatchInterface $routeMatch,
    private LanguageManagerInterface $languageManager,
    private DefaultLanguageResolverInterface $defaultLanguageResolver,
  ) {}

  /**
   * Implements hook_language_switch_links_alter().
   *
   * Runs first so that other modules can override the result.
   *
   * @phpstan-param array<string, array<string, mixed>> $links
   */
  #[Hook('language_switch_links_alter', order: Order::First)]
  public function languageSwitchLinksAlter(array &$links): void {
    $primaryLanguages = $this->defaultLanguageResolver->getDefaultLanguages();

    foreach ($links as $langcode => &$link) {
      $link['#abbreviation'] = $langcode;

      if (in_array($langcode, $primaryLanguages)) {
        $link['#primary_language'] = TRUE;
      }
    }
    unset($link);

    if (in_array($this->routeMatch->getRouteName(), ['system.401', 'system.403', 'system.404'])) {
      $this->disableAllLinks($links);
      return;
    }

    if ($entity = $this->getPageEntity()) {
      $this->markUntranslatedLinks($links, $entity);
    }
  }

  /**
   * Disables all links, so that crawlers cannot reach the error page routes.
   *
   * @phpstan-param array<string, array<string, mixed>> $links
   */
  private function disableAllLinks(array &$links): void {
    $currentLangcode = $this->languageManager
      ->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
      ->getId();

    foreach ($links as $langcode => &$link) {
      $this->disableLink($link);

      if ($langcode === $currentLangcode) {
        $link['#nolink'] = TRUE;
      }
    }
  }

  /**
   * Marks the links that have no published translation.
   *
   * @phpstan-param array<string, array<string, mixed>> $links
   */
  private function markUntranslatedLinks(array &$links, ContentEntityInterface $entity): void {
    foreach ($links as $langcode => &$link) {
      if (!$entity->hasTranslation($langcode)) {
        // Keep the URL, other modules may use it.
        $link['#untranslated'] = TRUE;
        continue;
      }

      $translation = $entity->getTranslation($langcode);
      if ($translation instanceof EntityPublishedInterface && !$translation->isPublished()) {
        $this->disableLink($link);
      }
    }
  }

  /**
   * Gets the content entity of the current page.
   */
  private function getPageEntity(): ?ContentEntityInterface {
    $parameters = $this->routeMatch->getRouteObject()?->getOption('parameters') ?? [];

    foreach (array_keys($parameters) as $name) {
      $entity = $this->routeMatch->getParameter((string) $name);

      if ($entity instanceof ContentEntityInterface && $entity->hasLinkTemplate('canonical')) {
        return $entity;
      }
    }

    return NULL;
  }

  /**
   * Disables a link.
   *
   * Core removes links the user has no access to. Replacing the URL keeps the
   * language visible in the switcher.
   *
   * @phpstan-param array<string, mixed> $link
   */
  private function disableLink(array &$link): void {
    $link['#untranslated'] = TRUE;
    $link['url'] = new Url('<nolink>');
  }

}
