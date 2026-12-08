<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\helfi_ai\ToneCheck\ToneCheckNotificationProvider;
use Drupal\helfi_ai\ToneCheck\ToneCheckPrecheck;
use Drupal\helfi_api_base\Environment\EnvironmentEnum;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\KernelTests\Core\Entity\EntityKernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\helfi_api_base\Traits\EnvironmentResolverTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * Tests the tone check notification provider.
 */
#[Group('helfi_ai')]
#[CoversClass(ToneCheckNotificationProvider::class)]
#[RunTestsInSeparateProcesses]
class ToneCheckNotificationProviderTest extends EntityKernelTestBase {

  use EnvironmentResolverTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'helfi_platform_config',
    'diff',
    'helfi_api_base',
    'config_rewrite',
    'node',
    'language',
    'helfi_ai',
    'system',
  ];

  /**
   * The permissions that allow the tone check notification.
   */
  private const array PERMISSIONS = [
    'access content',
    'edit any page content',
    'use helfi ai tone check',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('helfi_platform_config', ['helfi_entity_task']);
    $this->installConfig(['system', 'helfi_ai']);

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
  }

  /**
   * Gets the notifications of a page.
   *
   * @param string[] $permissions
   *   The permissions of the current user.
   * @param bool $pending
   *   Whether the page is flagged for the tone check.
   * @param bool $enabled
   *   Whether the tone check is enabled.
   *
   * @return array{0: \Drupal\helfi_platform_config\EntityNotifications\EntityNotification[], 1: \Drupal\Core\Cache\CacheableMetadata, 2: \Drupal\node\NodeInterface}
   *   The notifications, their cacheability and the page.
   */
  private function getNotifications(array $permissions, bool $pending = TRUE, bool $enabled = TRUE): array {
    $this->setActiveProject(Project::ASUMINEN, $enabled ? EnvironmentEnum::Test : EnvironmentEnum::Prod);
    $this->drupalSetUpCurrentUser(permissions: $permissions);
    $node = Node::create(['type' => 'page', 'title' => 'Page']);

    if ($pending) {
      $this->container->get(ToneCheckPrecheck::class)->registerEditorSave($node);
    }
    $node->save();

    $cacheability = new CacheableMetadata();
    $notifications = $this->container->get(ToneCheckNotificationProvider::class)->getNotifications($node, $cacheability);
    return [$notifications, $cacheability, $node];
  }

  /**
   * A pending page links to its tone check.
   */
  public function testPendingPage(): void {
    [$notifications, $cacheability, $node] = $this->getNotifications(self::PERMISSIONS);

    $this->assertCount(1, $notifications);
    $this->assertEquals('Check tone', (string) $notifications[0]->label);
    $this->assertSame('entity.node.edit_form', $notifications[0]->url->getRouteName());
    $this->assertSame(['helfi_ai' => 'tone_check'], $notifications[0]->url->getOption('query'));
    $this->assertContains('helfi_entity_task:node:' . $node->id(), $cacheability->getCacheTags());
    $this->assertContains('user.permissions', $cacheability->getCacheContexts());
  }

  /**
   * No notification is shown without a pending check, the feature or access.
   *
   * @param string[] $permissions
   *   The permissions of the current user.
   * @param bool $pending
   *   Whether the page is flagged for the tone check.
   * @param bool $enabled
   *   Whether the tone check is enabled.
   */
  #[TestWith([self::PERMISSIONS, FALSE, TRUE], 'not pending')]
  #[TestWith([self::PERMISSIONS, TRUE, FALSE], 'disabled')]
  #[TestWith([['access content', 'edit any page content'], TRUE, TRUE], 'no tone check permission')]
  #[TestWith([['access content', 'use helfi ai tone check'], TRUE, TRUE], 'no update access')]
  public function testNoNotification(array $permissions, bool $pending, bool $enabled): void {
    [$notifications, $cacheability, $node] = $this->getNotifications($permissions, $pending, $enabled);

    $this->assertSame([], $notifications);
    $this->assertContains('helfi_entity_task:node:' . $node->id(), $cacheability->getCacheTags());
    $this->assertContains('user.permissions', $cacheability->getCacheContexts());
  }

}
