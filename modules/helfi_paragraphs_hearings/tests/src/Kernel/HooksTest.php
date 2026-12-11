<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_paragraphs_hearings\Kernel;

use Drupal\Core\Entity\Display\EntityViewDisplayInterface;
use Drupal\external_entities\Entity\ExternalEntityType;
use Drupal\helfi_paragraphs_hearings\Hook\HearingsParagraphHooks;
use Drupal\KernelTests\KernelTestBase;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\Tests\helfi_api_base\Traits\ApiTestTrait;
use Drupal\Tests\helfi_api_base\Traits\LanguageManagerTrait;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/**
 * Tests hearing paragraph.
 */
class HooksTest extends KernelTestBase {

  use ApiTestTrait;
  use LanguageManagerTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'breakpoint',
    'paragraphs',
    'external_entities',
    'entity_reference_revisions',
    'helfi_platform_config',
    'config_rewrite',
    'diff',
    'helfi_api_base',
    'field',
    'file',
    'imagecache_external',
    'responsive_image',
    'text',
    'filter',
    'helfi_paragraphs_hearings',
    'system',
    'link',
    'user',
    'language',
    'helfi_api_base',
    'helfi_language_negotiator_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('paragraph');
    $this->installConfig(['helfi_paragraphs_hearings']);
    $this->setupLanguages();
  }

  /**
   * Test hearing paragraph.
   */
  public function testParagraph() {
    $client = $this->createMockHttpClient([
      // Success for each langcode.
      new Response(body: file_get_contents(dirname(__DIR__, 2) . '/fixtures/hearings.json')),
      new Response(body: file_get_contents(dirname(__DIR__, 2) . '/fixtures/hearings.json')),
      new Response(body: file_get_contents(dirname(__DIR__, 2) . '/fixtures/hearings.json')),
      // Empty response.
      new Response(body: json_encode([])),
      // Server refuses to brew coffee because it is, permanently, a teapot.
      new ClientException('I\'m a teapot', new Request('GET', ''), new Response(status: 418)),
    ]);
    $this->container->set('http_client', $client);

    $paragraph = Paragraph::create([
      'type' => 'hearings',
    ]);

    $build = [];

    $display = $this->prophesize(EntityViewDisplayInterface::class);
    $display->getComponent('list')->willReturn(['¯\_(ツ)_/¯']);

    $sut = HearingsParagraphHooks::create($this->container);

    $hearings = ExternalEntityType::load('helfi_hearings');

    $resultCountByLangcode = [
      'fi' => 3,
      'sv' => 1,
      'en' => 3,
    ];

    // Success.
    foreach ($resultCountByLangcode as $langcode => $count) {
      $build = [];
      $this->setOverrideLanguageCode($langcode);
      $sut->view($build, $paragraph, $display->reveal());
      $this->assertEquals($hearings->getPersistentCacheMaxAge(), $build['#cache']['max-age']);
      $this->assertNotEmpty($build['list'] ?? []);
      $this->assertCount($count, $build['list']);
    }

    // Empty response.
    $sut->view($build, $paragraph, $display->reveal());
    $this->assertEquals(60, $build['#cache']['max-age']);

    // Server failure.
    $sut->view($build, $paragraph, $display->reveal());
    $this->assertEquals(60, $build['#cache']['max-age']);
  }

}
