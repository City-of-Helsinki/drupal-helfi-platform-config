<?php

declare(strict_types=1);

namespace Drupal\helfi_platform_config\Hook;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Hook\Attribute\Hook;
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
   * @phpstan-param array<string, array<string, mixed>> $links
   */
  #[Hook('language_switch_links_alter')]
  public function markUntranslatedLinks(array &$links): void {
    $entity = FALSE;

    // Determine if the current route represents an entity.
    if (
      ($route = $this->routeMatch->getRouteObject()) &&
      ($parameters = $route->getOption('parameters'))
    ) {
      foreach ($parameters as $name => $options) {
        if (
          isset($options['type']) &&
          str_starts_with($options['type'], 'entity:')
        ) {
          $parameter = $this->routeMatch->getParameter($name);
          if (
            $parameter instanceof ContentEntityInterface &&
            $parameter->hasLinkTemplate('canonical')
          ) {
            $entity = $parameter;
            break;
          }
        }
      }
    }

    $primary_languages = $this->defaultLanguageResolver->getDefaultLanguages();

    // Compare the links with current entity and check for possible
    // translations.
    foreach ($links as $lang_code => &$link) {
      $link['#abbreviation'] = $lang_code;

      if (in_array($lang_code, $primary_languages)) {
        $link['#primary_language'] = TRUE;
      }

      if (!$entity instanceof ContentEntityInterface) {
        continue;
      }

      if (!$entity->hasTranslation($lang_code)) {
        $link['#untranslated'] = TRUE;
        continue;
      }

      if (
        method_exists($entity->getTranslation($lang_code), 'isPublished') &&
        !$entity->getTranslation($lang_code)->isPublished()
      ) {
        $link['#untranslated'] = TRUE;
      }
    }
  }

  /**
   * Implements hook_language_switch_links_alter().
   *
   * #UHF-9158 main languages must be always visible on language switcher.
   *
   * @phpstan-param array<string, array<string, mixed>> $links
   */
  #[Hook('language_switch_links_alter')]
  public function disableUnavailableLinks(array &$links): void {
    $params = $this->routeMatch->getParameters()->all();

    $entity = NULL;
    foreach ($params as $param) {
      if ($param instanceof ContentEntityInterface) {
        $entity = $param;
        break;
      }
    }

    if (!$entity || !$entity->isTranslatable()) {
      // UHF-10060: Disable the language links on 404-pages so that /system/404
      // route is not accessible for crawlers etc.
      if (in_array($this->routeMatch->getRouteName(), ['system.401', 'system.403', 'system.404'])) {
        $language = $this->languageManager->getCurrentLanguage(LanguageInterface::TYPE_CONTENT);

        foreach ($links as $langcode => &$link) {
          $this->disableLink($link);
          if ($language->getId() === $langcode) {
            $link['#nolink'] = TRUE;
          }
        }
      }

      return;
    }

    foreach ($links as $langcode => &$link) {
      if (!$entity->hasTranslation($langcode)) {
        continue;
      }

      $entity = $entity->getTranslation($langcode);
      if (!$entity instanceof EntityPublishedInterface || $entity->isPublished()) {
        continue;
      }

      $this->disableLink($link);
    }
  }

  /**
   * Set language link disabled.
   *
   * @param array $link
   *   Language link for language switcher.
   *
   * @phpstan-param array<string, mixed> $link
   */
  private function disableLink(array &$link): void {
    // Unpublished link won't pass url access check
    // Replace unpublished translation with another one and set it disabled.
    unset($link['url']);
    $link['#untranslated'] = TRUE;
    $link['url'] = new Url('<nolink>');
    $link['attributes']['class'][] = 'language-link--untranslated';
  }

}
