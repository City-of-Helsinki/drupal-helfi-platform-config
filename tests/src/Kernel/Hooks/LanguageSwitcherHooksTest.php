<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_platform_config\Kernel\Hooks;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Core\Theme\ThemePreprocess;
use Drupal\Core\Url;
use Drupal\helfi_platform_config\Hook\LanguageSwitcherHooks;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\helfi_api_base\Traits\LanguageManagerTrait;
use Drupal\Tests\helfi_platform_config\Kernel\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Routing\Route;

/**
 * Tests the language switcher hooks.
 */
#[Group('helfi_platform_config')]
#[RunTestsInSeparateProcesses]
final class LanguageSwitcherHooksTest extends KernelTestBase {

  use LanguageManagerTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'content_translation',
    'helfi_language_negotiator_test',
    'language',
    'node',
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system']);

    $this->setupLanguages();
    // An alternative language, not one of the primary languages.
    ConfigurableLanguage::createFromLangcode('uk')->save();

    foreach (['page', 'untranslatable'] as $type) {
      NodeType::create(['type' => $type, 'name' => $type])->save();
    }
    $this->container->get('content_translation.manager')->setEnabled('node', 'page', TRUE);
    $this->setOverrideLanguageCode('fi');
  }

  /**
   * Tests links on a page without an entity.
   */
  public function testNonEntityRoute(): void {
    $links = $this->getLinks('<front>');

    $this->assertUntranslated([], $links);
    $this->assertUrlRemoved([], $links);

    foreach ($links as $langcode => $link) {
      $this->assertSame($langcode, $link['#abbreviation']);
      $this->assertSame(in_array($langcode, ['fi', 'sv', 'en']), $link['#primary_language'] ?? FALSE);
      $this->assertArrayNotHasKey('#nolink', $link);
    }
  }

  /**
   * Tests published, unpublished and missing translations.
   */
  public function testTranslations(): void {
    $node = $this->createNode('page');
    $node->addTranslation('en', ['title' => 'en', 'status' => 1]);
    $node->addTranslation('sv', ['title' => 'sv', 'status' => 0]);
    $node->save();

    $links = $this->getEntityLinks($node);

    $this->assertUntranslated(['sv', 'uk'], $links);
    // Missing translations must keep their URL.
    $this->assertUrlRemoved(['sv'], $links);
  }

  /**
   * Tests an entity that cannot be translated.
   */
  public function testUntranslatableEntity(): void {
    $links = $this->getEntityLinks($this->createNode('untranslatable'));

    $this->assertUntranslated(['en', 'sv', 'uk'], $links);
    $this->assertUrlRemoved([], $links);
  }

  /**
   * Tests missing translations on a preview page.
   */
  public function testPreview(): void {
    $links = $this->getLinks(
      'entity.node.preview',
      new Route('/test/{node_preview}', options: ['parameters' => ['node_preview' => ['type' => 'node_preview']]]),
      ['node_preview' => $this->createNode('page')],
    );

    $this->assertUntranslated(['en', 'sv', 'uk'], $links);
  }

  /**
   * Tests that all links are disabled on error pages.
   */
  public function testErrorPages(): void {
    foreach (['system.401', 'system.403', 'system.404'] as $route) {
      $links = $this->getLinks($route);

      $this->assertUntranslated(['fi', 'sv', 'en', 'uk'], $links);
      $this->assertUrlRemoved(['fi', 'sv', 'en', 'uk'], $links);

      foreach ($links as $langcode => $link) {
        $this->assertSame($langcode === 'fi', $link['#nolink'] ?? FALSE);
      }
    }
  }

  /**
   * Tests the state of the rendered items.
   */
  public function testItemState(): void {
    $node = $this->createNode('page');
    $node->addTranslation('en', ['title' => 'en', 'status' => 1]);
    $node->save();

    $items = $this->getItems($this->getEntityLinks($node));

    $this->assertSame(
      ['en' => 'link', 'fi' => 'current', 'sv' => 'untranslated', 'uk' => 'untranslated'],
      array_map(static fn (array $item) => $item['state'], $items),
    );
    $this->assertSame(['sv'], array_keys(array_filter($items, static fn (array $item) => isset($item['toast']))));
    $this->assertSame(['uk'], array_keys(array_filter($items, static fn (array $item) => $item['is_alternative'])));

    foreach ($items as $langcode => $item) {
      $this->assertSame($langcode, $item['langcode']);
      $this->assertSame($langcode, $item['link']['#url']->getOption('language')->getId());
    }
  }

  /**
   * Tests that the current language is untranslated on error pages.
   */
  public function testItemStateOnErrorPage(): void {
    foreach ($this->getItems($this->getLinks('system.404')) as $langcode => $item) {
      $this->assertSame('untranslated', $item['state']);
      $this->assertSame($langcode !== 'uk', isset($item['toast']));
    }
  }

  /**
   * Tests that changes made by other modules are respected.
   */
  public function testItemStateOverrides(): void {
    $links = $this->getEntityLinks($this->createNode('page'));
    $links['sv']['#untranslated'] = FALSE;
    $items = $this->getItems($links);
    $this->assertSame('link', $items['sv']['state']);
    $this->assertArrayNotHasKey('toast', $items['sv']);

    $links = $this->getLinks('<front>');
    $links['sv']['#untranslated'] = TRUE;
    $this->assertSame('untranslated', $this->getItems($links)['sv']['state']);
  }

  /**
   * Tests that toasts are in the language of the link.
   */
  public function testToastLanguage(): void {
    foreach (['fi', 'sv', 'en'] as $langcode) {
      $this->setOverrideLanguageCode($langcode);
      $items = $this->getItems($this->getLinks('system.404'));

      $this->assertSame('Siirry etusivulle', $items['fi']['toast']['link_title']);
      $this->assertSame('Gå till startsidan', $items['sv']['toast']['link_title']);
      $this->assertSame('Please go to the homepage', $items['en']['toast']['link_title']);
      $this->assertSame('sv', $items['sv']['toast']['link_url']->getOption('language')->getId());
    }
  }

  /**
   * Tests that the preprocess hook runs when the switcher is rendered.
   */
  public function testRender(): void {
    $links = $this->getLinks('<front>');
    $build = ['#theme' => 'links__language_block', '#links' => $links];
    $this->container->get('renderer')->renderInIsolation($build);

    foreach ($links as $langcode => $link) {
      $this->assertSame($langcode, $link['url']->getOption('language')?->getId());
    }
  }

  /**
   * Creates a published Finnish node.
   */
  private function createNode(string $type): Node {
    $node = Node::create([
      'type' => $type,
      'title' => 'fi',
      'langcode' => 'fi',
      'status' => 1,
    ]);
    $node->save();
    return $node;
  }

  /**
   * Gets the altered links on the canonical page of an entity.
   *
   * @return array<string, array<string, mixed>>
   *   The links.
   */
  private function getEntityLinks(ContentEntityInterface $entity): array {
    $type = $entity->getEntityTypeId();

    return $this->getLinks(
      "entity.$type.canonical",
      new Route("/test/{{$type}}", options: ['parameters' => [$type => ['type' => "entity:$type"]]]),
      [$type => $entity],
    );
  }

  /**
   * Gets the altered links on a route.
   *
   * @phpstan-param array<string, mixed> $parameters
   *
   * @return array<string, array<string, mixed>>
   *   The links.
   */
  private function getLinks(string $routeName, Route $route = new Route('/test'), array $parameters = []): array {
    $this->container->set('current_route_match', new RouteMatch($routeName, $route, $parameters, $parameters));

    $type = LanguageInterface::TYPE_CONTENT;
    $url = new Url('<front>');
    $links = [];
    foreach ($this->languageManager()->getNativeLanguages() as $langcode => $language) {
      $links[$langcode] = [
        'url' => clone $url,
        'title' => $language->getName(),
        'language' => $language,
      ];
    }
    $this->container->get('module_handler')
      ->alter('language_switch_links', $links, $type, $url);

    return $links;
  }

  /**
   * Gets the items passed to the template.
   *
   * @phpstan-param array<string, array<string, mixed>> $links
   *
   * @return array<string, array<string, mixed>>
   *   The items.
   */
  private function getItems(array $links): array {
    $variables = ['links' => $links, 'heading' => []];
    $this->container->get(ThemePreprocess::class)->preprocessLinks($variables);

    $hooks = $this->container->get(LanguageSwitcherHooks::class);
    $this->assertInstanceOf(LanguageSwitcherHooks::class, $hooks);
    $hooks->preprocessLanguageBlock($variables);

    return $variables['links'];
  }

  /**
   * Asserts which languages are marked as untranslated.
   *
   * @phpstan-param string[] $expected
   * @phpstan-param array<string, array<string, mixed>> $links
   */
  private function assertUntranslated(array $expected, array $links): void {
    $actual = array_filter($links, static fn (array $link) => !empty($link['#untranslated']));
    $this->assertEqualsCanonicalizing($expected, array_keys($actual));
  }

  /**
   * Asserts which languages have their URL removed.
   *
   * @phpstan-param string[] $expected
   * @phpstan-param array<string, array<string, mixed>> $links
   */
  private function assertUrlRemoved(array $expected, array $links): void {
    $actual = array_filter($links, static fn (array $link) => $link['url']->getRouteName() === '<nolink>');
    $this->assertEqualsCanonicalizing($expected, array_keys($actual));
  }

}
