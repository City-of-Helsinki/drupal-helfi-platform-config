<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Kernel\District;

use Drupal\helfi_ai\District\DistrictGuessItem;
use Drupal\helfi_ai\District\DistrictGuessProcessor;
use Drupal\helfi_ai\Plugin\QueueWorker\DistrictGuessQueueWorker;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Tests the district guess queue worker.
 */
#[Group('helfi_ai')]
#[CoversClass(DistrictGuessQueueWorker::class)]
#[UsesClass(DistrictGuessItem::class)]
#[RunTestsInSeparateProcesses]
class DistrictGuessQueueWorkerTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'helfi_platform_config',
    'diff',
    'helfi_api_base',
    'config_rewrite',
    'node',
    'user',
    'language',
    'helfi_ai',
    'system',
  ];

  /**
   * Creates the worker with a mocked processor.
   *
   * @param \Drupal\helfi_ai\District\DistrictGuessProcessor $processor
   *   The processor.
   *
   * @return \Drupal\helfi_ai\Plugin\QueueWorker\DistrictGuessQueueWorker
   *   The worker.
   */
  private function createWorker(DistrictGuessProcessor $processor): DistrictGuessQueueWorker {
    $this->container->set(DistrictGuessProcessor::class, $processor);
    $worker = $this->container->get('plugin.manager.queue_worker')->createInstance(DistrictGuessQueueWorker::class);
    $this->assertInstanceOf(DistrictGuessQueueWorker::class, $worker);
    return $worker;
  }

  /**
   * Tests that an item is passed to the processor.
   */
  public function testProcessesItem(): void {
    $item = new DistrictGuessItem('node', '12', 'sv', 1765000000);
    $processor = $this->createMock(DistrictGuessProcessor::class);
    $processor->expects($this->once())
      ->method('process')
      ->with($this->identicalTo($item));

    $this->createWorker($processor)->processItem($item);
  }

  /**
   * Tests that other data is skipped.
   *
   * @param mixed $data
   *   The queue item data.
   */
  #[TestWith(['node:12:fi'])]
  #[TestWith([['entity_type' => 'node', 'entity_id' => '12', 'langcode' => 'fi', 'claim' => 1]])]
  #[TestWith([NULL])]
  public function testSkipsOtherData(mixed $data): void {
    $processor = $this->createMock(DistrictGuessProcessor::class);
    $processor->expects($this->never())->method('process');

    $this->createWorker($processor)->processItem($data);
  }

}
