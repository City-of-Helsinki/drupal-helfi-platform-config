<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_platform_config\Unit\EventSubscriber;

use Drupal\elasticsearch_connector\Event\BaseParamsEvent;
use Drupal\elasticsearch_connector\Event\DeleteParamsEvent;
use Drupal\elasticsearch_connector\Event\IndexParamsEvent;
use Drupal\helfi_platform_config\EventSubscriber\ElasticsearchParamsSubscriber;
use Drupal\helfi_platform_config\MultisiteSearch;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\PhpUnit\ProphecyTrait;
use Prophecy\Prophecy\ObjectProphecy;

/**
 * Tests the Elasticsearch Params EventSubscriber.
 */
#[CoversClass(ElasticsearchParamsSubscriber::class)]
#[Group('helfi_platform_config')]
class ElasticsearchParamsSubscriberTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * The MultisiteSearch.
   *
   * @var \Prophecy\Prophecy\ObjectProphecy<\Drupal\helfi_platform_config\MultisiteSearch>
   */
  protected ObjectProphecy $multisiteSearch;

  /**
   * The EventSubscriber to test.
   *
   * @var \Drupal\helfi_platform_config\EventSubscriber\ElasticsearchParamsSubscriber
   */
  protected ElasticsearchParamsSubscriber $eventSubscriber;

  /**
   * Params used as the default event body.
   *
   * @var array<string, mixed>
   */
  protected array $params;


  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->params = [
      'body' => [
        [
          'index' => [
            '_id' => 'item_1_to_index',
          ],
        ],
        [
          'delete' => [
            '_id' => 'item_1_to_delete',
          ],
        ],
      ],
    ];

    $this->multisiteSearch = $this->prophesize(MultisiteSearch::class);
    $this->multisiteSearch->addPrefixToId('item_1_to_index')->willReturn('has_prefix_item_1_to_index');
    $this->multisiteSearch->addPrefixToId('item_1_to_delete')->willReturn('has_prefix_item_1_to_delete');

    $this->eventSubscriber = new ElasticsearchParamsSubscriber(
      $this->multisiteSearch->reveal(),
    );
  }

  /**
   * Tests the prefixItemIds method when index is multisite.
   */
  public function testPrefixItemIdsWhenIndexIsMultisite(): void {
    $this->multisiteSearch->isMultisiteIndex('test_index')->willReturn(TRUE);
    $event = $this->createEvent('test_index', $this->params);

    $this->eventSubscriber->prefixItemIds($event);

    $this->assertSame([
      'body' => [
        [
          'index' => [
            '_id' => 'has_prefix_item_1_to_index',
          ],
        ],
        [
          'delete' => [
            '_id' => 'has_prefix_item_1_to_delete',
          ],
        ],
      ],
    ], $event->getParams());
  }

  /**
   * Tests the prefixItemIds method when index is not multisite.
   */
  public function testPrefixItemIdsWhenIndexIsNotMultisite(): void {
    $this->multisiteSearch->isMultisiteIndex('test_index')->willReturn(FALSE);
    $event = $this->createEvent('test_index', $this->params);

    $this->eventSubscriber->prefixItemIds($event);

    $this->assertSame($this->params, $event->getParams());
  }

  /**
   * Creates a params event.
   *
   * @param string $index
   *   The index name.
   * @param array<string, mixed> $params
   *   The bulk params.
   */
  private function createEvent(string $index, array $params): BaseParamsEvent {
    return new IndexParamsEvent($index, $params, $index);
  }

}
