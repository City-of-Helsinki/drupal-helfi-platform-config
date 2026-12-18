<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Unit\EventSubscriber;

use Drupal\elasticsearch_connector\Event\BaseParamsEvent;
use Drupal\elasticsearch_connector\Event\DeleteParamsEvent;
use Drupal\elasticsearch_connector\Event\IndexParamsEvent;
use Drupal\helfi_api_base\Cache\CacheTagInvalidatorInterface;
use Drupal\helfi_platform_config\EventSubscriber\ElasticsearchParamsSubscriber;
use Drupal\helfi_platform_config\MultisiteSearch;
use Drupal\helfi_search\EventSubscriber\EmbeddingsCacheTagSubscriber;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Tests the embeddings cache tag subscriber.
 */
#[Group('helfi_search')]
class EmbeddingsCacheTagSubscriberTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The cache tag invalidator.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\helfi_api_base\Cache\CacheTagInvalidatorInterface>
   */
  private ObjectProphecy $cacheTagInvalidator;

  /**
   * The subscriber to test.
   */
  private EmbeddingsCacheTagSubscriber $subscriber;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->cacheTagInvalidator = $this->prophesize(CacheTagInvalidatorInterface::class);
    $this->subscriber = new EmbeddingsCacheTagSubscriber($this->cacheTagInvalidator->reveal());
  }

  /**
   * Tests that indexed and deleted documents invalidate their cache tags.
   *
   * @param \Drupal\elasticsearch_connector\Event\BaseParamsEvent $event
   *   The event with unprefixed item ids.
   */
  #[DataProvider('eventProvider')]
  public function testRunsAfterItemIdsArePrefixed(BaseParamsEvent $event): void {
    $multisiteSearch = $this->prophesize(MultisiteSearch::class);
    $multisiteSearch->isMultisiteIndex('embeddings')->willReturn(TRUE);
    $multisiteSearch->addPrefixToId(Argument::type('string'))
      ->will(static fn (array $args): string => 'site_etusivu/' . $args[0]);

    $dispatcher = new EventDispatcher();
    $dispatcher->addSubscriber($this->subscriber);
    $dispatcher->addSubscriber(new ElasticsearchParamsSubscriber($multisiteSearch->reveal()));

    // The tags must have the prefixed item ids, so the subscriber must run
    // after ElasticsearchParamsSubscriber has prefixed them.
    $this->cacheTagInvalidator->invalidateTags([
      'helfi_multisite_content:site_etusivu/entity:node/1:fi',
      'helfi_multisite_content:site_etusivu/entity:node/2:fi',
    ])->shouldBeCalledOnce();

    $dispatcher->dispatch($event);
  }

  /**
   * Data provider for testRunsAfterItemIdsArePrefixed().
   *
   * @return array<string, array{\Drupal\elasticsearch_connector\Event\BaseParamsEvent}>
   *   The test cases.
   */
  public static function eventProvider(): array {
    return [
      // Bulk index body: an action row followed by the document.
      'index' => [
        new IndexParamsEvent('embeddings', [
          'body' => [
            ['index' => ['_id' => 'entity:node/1:fi']],
            ['search_api_id' => ['entity:node/1:fi']],
            ['index' => ['_id' => 'entity:node/2:fi']],
            ['search_api_id' => ['entity:node/2:fi']],
          ],
        ], 'embeddings'),
      ],
      // Unpublished and deleted entities are deleted from the index.
      'delete' => [
        new DeleteParamsEvent('embeddings', [
          'body' => [
            ['delete' => ['_id' => 'entity:node/1:fi']],
            ['delete' => ['_id' => 'entity:node/2:fi']],
          ],
        ]),
      ],
    ];
  }

  /**
   * Tests that nothing is invalidated when there are no documents.
   *
   * @param string $index
   *   The index name.
   * @param array<string, mixed> $params
   *   The bulk params.
   */
  #[DataProvider('noInvalidationProvider')]
  public function testNoInvalidation(string $index, array $params): void {
    $this->cacheTagInvalidator->invalidateTags(Argument::any())->shouldNotBeCalled();

    $this->subscriber->invalidateCacheTags(new IndexParamsEvent($index, $params, $index));
  }

  /**
   * Data provider for testNoInvalidation().
   *
   * @return array<string, array{string, array<string, mixed>}>
   *   The test cases.
   */
  public static function noInvalidationProvider(): array {
    return [
      'other index' => ['news', ['body' => [['index' => ['_id' => 'entity:node/1:fi']]]]],
      'empty body' => ['embeddings', ['body' => []]],
      'no ids' => ['embeddings', ['body' => [['search_api_id' => ['entity:node/1:fi']]]]],
    ];
  }

}
