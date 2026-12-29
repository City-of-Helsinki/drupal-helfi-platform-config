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

  /**
   * Toast texts, always shown in the language the link switches to.
   */
  private const array TOASTS = [
    'en' => [
      'text' => "This page is not available in English. Go to the homepage to access the website's English-language content.",
      'link_title' => 'Please go to the homepage',
      'close_label' => 'Close the popup',
    ],
    'fi' => [
      'text' => 'Tätä sivua ei ole suomeksi. Löydät muuta suomenkielistä sisältöä etusivun kautta.',
      'link_title' => 'Siirry etusivulle',
      'close_label' => 'Sulje ponnahdusikkuna',
    ],
    'sv' => [
      'text' => 'Denna sida finns inte på svenska. Gå till startsidan för att se annat material på svenska.',
      'link_title' => 'Gå till startsidan',
      'close_label' => 'Stäng popup-fönstret',
    ],
  ];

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
   * Implements hook_preprocess_HOOK() for links__language_block.
   *
   * Resolves the final state here, because other modules can change the links
   * in their own hook_language_switch_links_alter().
   *
   * @phpstan-param array<string, mixed> $variables
   */
  #[Hook('preprocess_links__language_block')]
  public function preprocessLanguageBlock(array &$variables): void {
    $currentLangcode = $this->getCurrentLangcode();

    foreach ($variables['links'] as $langcode => &$item) {
      $language = $this->languageManager->getLanguage($langcode);

      if (!$language || !isset($item['link'])) {
        continue;
      }
      $item['link']['#url']->setOption('language', $language);

      $options = $item['link']['#options'];
      $noLink = !empty($options['#nolink']);

      $item['langcode'] = $langcode;
      $item['is_alternative'] = empty($options['#primary_language']);
      $item['state'] = match (TRUE) {
        $langcode === $currentLangcode && !$noLink => 'current',
        $noLink || !empty($options['#untranslated']) => 'untranslated',
        default => 'link',
      };

      if ($item['state'] === 'untranslated' && !$item['is_alternative'] && isset(self::TOASTS[$langcode])) {
        $item['toast'] = self::TOASTS[$langcode] + [
          'link_url' => new Url('<front>', options: ['language' => $language]),
        ];
      }
    }
  }

  /**
   * Gets the current content language code.
   */
  private function getCurrentLangcode(): string {
    return $this->languageManager
      ->getCurrentLanguage(LanguageInterface::TYPE_CONTENT)
      ->getId();
  }

  /**
   * Disables all links, so that crawlers cannot reach the error page routes.
   *
   * @phpstan-param array<string, array<string, mixed>> $links
   */
  private function disableAllLinks(array &$links): void {
    $currentLangcode = $this->getCurrentLangcode();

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
