<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Traits;

use Drupal\Core\DependencyInjection\ContainerBuilder;

/**
 * Adds recommendation settings to test entity bundles.
 */
trait RecommendationBundlesTrait {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);

    $container->setParameter('helfi_search.recommendation_bundles', [
      ...$container->getParameter('helfi_search.recommendation_bundles'),
      ['entity_type' => 'entity_test_mulrevpub', 'bundle' => 'entity_test_mulrevpub'],
      [
        'entity_type' => 'entity_test_mulrevpub',
        'bundle' => 'fixed',
        'instances' => ['etusivu'],
        'content_types' => ['node' => ['news_item']],
      ],
    ]);
  }

}
