<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Plugin\Block;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Block\Attribute\Block;
use Drupal\Core\Block\BlockBase;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Htmx\Htmx;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Drupal\helfi_platform_config\EntityVersionMatcher;
use Drupal\helfi_search\Recommendations\RecommendationSettings;

/**
 * Recommends related content with a vector search.
 */
#[Block(
  id: "helfi_search_recommendations",
  admin_label: new TranslatableMarkup("Recommended content", options: ["context" => "Helfi search recommendations"]),
)]
final class RecommendationsBlock extends BlockBase implements ContainerFactoryPluginInterface {

  /**
   * {@inheritdoc}
   *
   * @phpstan-param array<string, mixed> $configuration
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    protected readonly RecommendationSettings $settings,
    protected readonly EntityVersionMatcher $entityVersionMatcher,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function build(): array {
    $entity = $this->getEntity();

    if (!$entity) {
      return [];
    }

    $build = [
      '#cache' => [
        'contexts' => ['url.path', 'languages:language_content'],
      ],
      'recommendations' => [
        '#type' => 'html_tag',
        '#tag' => 'div',
        '#value' => '',
      ],
    ];

    // The recommendations are loaded with HTMX, so that the page itself
    // does not depend on Elasticsearch.
    (new Htmx())
      ->get(Url::fromRoute('helfi_search.recommendations', [
        'entity_type' => $entity->getEntityTypeId(),
        'entity' => $entity->id(),
      ]))
      ->trigger('load')
      ->applyTo($build['recommendations']);

    return $build;
  }

  /**
   * {@inheritdoc}
   */
  protected function blockAccess(AccountInterface $account): AccessResultInterface {
    $entity = $this->getEntity();

    if (!$entity) {
      return AccessResult::forbidden()->addCacheContexts(['url.path']);
    }

    return AccessResult::allowedIf($this->settings->showBlock($entity))
      ->addCacheContexts(['url.path'])
      ->addCacheableDependency($entity);
  }

  /**
   * Gets the entity of the current page.
   */
  private function getEntity(): ?ContentEntityInterface {
    ['entity' => $entity] = $this->entityVersionMatcher->getType();

    return $entity instanceof ContentEntityInterface ? $entity : NULL;
  }

}
