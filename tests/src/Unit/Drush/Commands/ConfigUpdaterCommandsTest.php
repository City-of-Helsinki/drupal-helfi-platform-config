<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_platform_config\Unit\Drush\Commands;

use Drupal\Core\Extension\Extension;
use Drupal\config_rewrite\ConfigRewriterInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\helfi_platform_config\ConfigUpdate\ConfigUpdaterInterface;
use Drupal\helfi_platform_config\Drush\Commands\ConfigUpdaterCommands;
use Drupal\Tests\UnitTestCase;
use Prophecy\Argument;
use Prophecy\PhpUnit\ProphecyTrait;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Unit tests for Drush commands.
 *
 * @group helfi_platform_config
 * @coversDefaultClass \Drupal\helfi_platform_config\Drush\Commands\ConfigUpdaterCommands
 */
class ConfigUpdaterCommandsTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * Gets the SUT.
   *
   * @return \Drupal\helfi_platform_config\Drush\Commands\ConfigUpdaterCommands
   *   The SUT.
   */
  private function getSut(
    ?ConfigUpdaterInterface $configUpdater = NULL,
    ?ConfigRewriterInterface $configRewriter = NULL,
    ?ModuleHandlerInterface $moduleHandler = NULL,
  ) : ConfigUpdaterCommands {
    if (!$configUpdater) {
      $configUpdater = $this->prophesize(ConfigUpdaterInterface::class)->reveal();
    }
    if (!$configRewriter) {
      $configRewriter = $this->prophesize(ConfigRewriterInterface::class)->reveal();
    }
    if (!$moduleHandler) {
      $moduleHandler = $this->prophesize(ModuleHandlerInterface::class)->reveal();
    }
    $sut = new ConfigUpdaterCommands($configUpdater, $configRewriter, $moduleHandler);

    $output = $this->prophesize(OutputInterface::class);
    $input = $this->prophesize(InputInterface::class);
    $sut->restoreState($input->reveal(), $output->reveal());
    return $sut;
  }

  /**
   * Tests the update command.
   */
  public function testUpdate() : void {
    $module = $this->prophesize(Extension::class);
    $module->getPath()
      ->shouldBeCalled()
      ->willReturn(DRUPAL_ROOT . '/modules/contrib/helfi_platform_config');

    $moduleHandler = $this->prophesize(ModuleHandlerInterface::class);
    $moduleHandler->moduleExists(Argument::any())
      ->shouldBeCalled()
      ->willReturn(TRUE);
    $moduleHandler->getModule('helfi_platform_config')
      ->shouldBeCalled()
      ->willReturn($module->reveal());

    $configUpdater = $this->prophesize(ConfigUpdaterInterface::class);
    $configUpdater->update('helfi_platform_config', Argument::cetera())
      ->shouldBeCalledOnce();

    $sut = $this->getSut(
      configUpdater: $configUpdater->reveal(),
      moduleHandler: $moduleHandler->reveal(),
    );
    $sut->update();
  }

  /**
   * Tests the order in which the modules are updated.
   */
  public function testUpdateOrder() : void {
    $module = $this->prophesize(Extension::class);
    $module->getPath()
      ->willReturn(DRUPAL_ROOT . '/modules/contrib/helfi_platform_config');

    $moduleHandler = $this->prophesize(ModuleHandlerInterface::class);
    $moduleHandler->moduleExists(Argument::any())->willReturn(TRUE);
    $moduleHandler->getModule('helfi_platform_config')->willReturn($module->reveal());

    $updated = [];
    $configUpdater = $this->prophesize(ConfigUpdaterInterface::class);
    $configUpdater->update(Argument::cetera())
      ->shouldBeCalledOnce()
      ->will(function (array $args) use (&$updated) : void {
        $updated = $args;
      });

    $sut = $this->getSut(
      configUpdater: $configUpdater->reveal(),
      moduleHandler: $moduleHandler->reveal(),
    );
    $sut->update();

    // The main module is updated first, then helfi_base_content, which
    // provides the shared field storages.
    $this->assertSame('helfi_platform_config', $updated[0]);
    $this->assertSame('helfi_base_content', $updated[1]);

    // The rest of the submodules are updated in alphabetical order.
    $rest = array_slice($updated, 2);
    $this->assertNotContains('helfi_base_content', $rest);
    $this->assertContains('helfi_node_page', $rest);
    $sorted = $rest;
    sort($sorted);
    $this->assertSame($sorted, $rest);
  }

}
