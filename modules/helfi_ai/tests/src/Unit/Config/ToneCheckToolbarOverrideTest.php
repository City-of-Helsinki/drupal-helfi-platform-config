<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\Config;

use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\helfi_ai\Config\ToneCheckToolbarOverride;
use Drupal\helfi_api_base\Environment\ActiveProjectRoles;
use Drupal\helfi_api_base\Environment\EnvironmentResolverException;
use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_api_base\Environment\ProjectMetadata;
use Drupal\helfi_api_base\Environment\ProjectRoleEnum;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Test the tone check toolbar config override.
 */
#[Group('helfi_ai')]
#[CoversClass(ToneCheckToolbarOverride::class)]
class ToneCheckToolbarOverrideTest extends UnitTestCase {

  use ProphecyTrait;

  /**
   * Build the override with a mocked config storage.
   *
   * @param bool $hasPermission
   *   Whether user has permission to view tone check button.
   * @param array<string, array<mixed>> $stored
   *   Stored editor config keyed by config name.
   * @param string|null $environment
   *   The active environment name.
   * @param bool $core
   *   Whether the project has the core role.
   *
   * @return \Drupal\helfi_ai\Config\ToneCheckToolbarOverride
   *   The override under test.
   */
  private function createOverride(
    bool $hasPermission,
    array $stored = [],
    ?string $environment = 'test',
    bool $core = TRUE,
  ): ToneCheckToolbarOverride {
    $storage = $this->prophesize(StorageInterface::class);
    $environmentResolver = $this->prophesize(EnvironmentResolverInterface::class);

    if ($environment === NULL) {
      $environmentResolver->getActiveEnvironmentName()->willThrow(new EnvironmentResolverException());
    }
    else {
      $environmentResolver->getActiveEnvironmentName()->willReturn($environment);
    }
    $environmentResolver->getActiveProject()->willReturn(new Project(
      'test',
      new ProjectMetadata('https://github.com/City-of-Helsinki/test'),
      roles: $core ? [ProjectRoleEnum::Core] : [],
    ));
    $currentUser = $this->prophesize(AccountProxyInterface::class);
    $currentUser->hasPermission('use helfi ai tone check')->willReturn($hasPermission);

    foreach ($stored as $name => $data) {
      $storage->read($name)->willReturn($data);
    }
    return new ToneCheckToolbarOverride(
      $storage->reveal(),
      $currentUser->reveal(),
      new ActiveProjectRoles($environmentResolver->reveal()),
      $environmentResolver->reveal(),
    );
  }

  /**
   * Build an editor config array with the toolbar items.
   *
   * @param string[] $items
   *   The toolbar items.
   *
   * @return array<string, mixed>
   *   The editor config.
   */
  private function editor(array $items): array {
    return ['settings' => ['toolbar' => ['items' => $items]]];
  }

  /**
   * Test that the button is inserted.
   */
  public function testButtonInsertedBeforeSourceEditing(): void {
    $override = $this->createOverride(TRUE, [
      'editor.editor.full_html' => $this->editor(['bold', '|', 'sourceEditing']),
    ]);
    $overrides = $override->loadOverrides(['editor.editor.full_html']);

    $this->assertSame(
      ['bold', '|', 'aiToneCheck', '|', 'sourceEditing'],
      $overrides['editor.editor.full_html']['settings']['toolbar']['items'],
    );

    $override = $this->createOverride(TRUE, [
      'editor.editor.full_html' => $this->editor(['bold', 'aiToneCheck', 'sourceEditing']),
    ]);
    $this->assertSame([], $override->loadOverrides(['editor.editor.full_html']));
  }

  /**
   * No button is added without the tone check permission.
   */
  public function testNoButtonWithoutPermission(): void {
    $override = $this->createOverride(FALSE, [
      'editor.editor.full_html' => $this->editor(['bold', 'sourceEditing']),
    ]);
    $this->assertSame([], $override->loadOverrides(['editor.editor.full_html']));
  }

  /**
   * The button is added only on core sites in the enabled environments.
   *
   * @todo UHF-13927 Remove when AI tone check is enabled in production.
   */
  #[DataProvider('environmentProvider')]
  public function testButtonVisibilityPerEnvironment(?string $environment, bool $core, bool $expected): void {
    $override = $this->createOverride(TRUE, [
      'editor.editor.full_html' => $this->editor(['bold', 'sourceEditing']),
    ], $environment, $core);

    $this->assertSame($expected, $override->loadOverrides(['editor.editor.full_html']) !== [], 'Button visibility matches the environment.');
  }

  /**
   * Data provider for environment visibility.
   *
   * @return array<string, array{0: ?string, 1: bool, 2: bool}>
   *   The environment, core role and expected visibility.
   *
   * @todo UHF-13927 Remove when AI tone check is enabled in production.
   */
  public static function environmentProvider(): array {
    return [
      'core local' => ['local', TRUE, TRUE],
      'core dev' => ['dev', TRUE, FALSE],
      'core test' => ['test', TRUE, TRUE],
      'core stage' => ['stage', TRUE, FALSE],
      'core prod' => ['prod', TRUE, FALSE],
      'non-core test' => ['test', FALSE, FALSE],
      'unknown environment' => [NULL, TRUE, FALSE],
    ];
  }

}
