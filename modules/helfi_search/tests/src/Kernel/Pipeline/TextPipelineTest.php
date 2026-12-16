<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Kernel\Pipeline;

use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Drupal\helfi_search\Pipeline\Chunk;
use Drupal\helfi_search\Pipeline\ContentChunker;
use Drupal\helfi_search\Pipeline\HtmlCleaner;
use Drupal\helfi_search\Pipeline\HtmlExtractor;
use Drupal\helfi_search\Pipeline\ChunkAnnotator;
use Drupal\helfi_search\Pipeline\PipelineException;
use Drupal\helfi_search\Pipeline\RedirectException;
use Drupal\helfi_search\Pipeline\TextPipeline;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\helfi_api_base\Traits\ApiTestTrait;
use Drupal\Tests\helfi_search\Traits\IgnoredClassesConfigFactoryTrait;
use Drupal\Tests\node\Traits\NodeCreationTrait;
use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Prophecy\PhpUnit\ProphecyTrait;

/**
 * Tests for the TextPipeline.
 */
#[Group('helfi_search')]
#[RunTestsInSeparateProcesses]
class TextPipelineTest extends KernelTestBase {

  use ProphecyTrait;
  use NodeCreationTrait;
  use ApiTestTrait;
  use IgnoredClassesConfigFactoryTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'path_alias',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installEntitySchema('node');
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');

    NodeType::create(['type' => 'page'])->save();
  }

  /**
   * Tests process returns chunks for a single entity.
   */
  public function testProcessReturnsChunks(): void {
    $pipeline = $this->getSut(
      [new Response(body: '<html><body><h1>Test Article</h1><p>Helsinki</p></body></html>')],
    );

    $node = $this->createNode([
      'title' => 'Test Article',
      'type' => 'page',
    ]);

    $document = $pipeline->process($node);

    $this->assertSame("# Test Article\n\nHelsinki", $document->markdown);
    $this->assertCount(1, $document->chunks);
    $this->assertInstanceOf(Chunk::class, $document->chunks[0]);
    $this->assertStringContainsString('Helsinki', (string) $document->chunks[0]);
    $this->assertStringContainsString('Helsinki', $document->chunks[0]->snippet);
  }

  /**
   * Tests that redirects are not followed.
   */
  public function testRedirectFailsPipeline(): void {
    $pipeline = $this->getSut([
      new Response(302, ['Location' => 'https://example.com/elsewhere']),
      // Following the redirect would extract content from this response.
      new Response(body: '<html><body><h1>Elsewhere</h1><p>Other page</p></body></html>'),
    ]);

    $node = $this->createNode([
      'title' => 'Redirected',
      'type' => 'page',
    ]);

    $this->expectException(RedirectException::class);
    $pipeline->process($node);
  }

  /**
   * Tests that a failing entity causes the whole pipeline to fail.
   */
  public function testFailingEntityFailsPipeline(): void {
    $pipeline = $this->getSut(
      [new TransferException('Connection error')],
    );

    $node = $this->createNode([
      'title' => 'Fails',
      'type' => 'page',
    ]);

    $this->expectException(PipelineException::class);
    $this->expectExceptionMessage('Connection error');
    $pipeline->process($node);
  }

  /**
   * Build the TextPipeline with a mocked HTTP client.
   *
   * @param \GuzzleHttp\Exception\GuzzleException[]|\Psr\Http\Message\ResponseInterface[] $responses
   *   Guzzle responses (or exceptions) to queue in the mock HTTP client.
   */
  private function getSut(array $responses): TextPipeline {
    $environmentResolver = $this->prophesize(EnvironmentResolverInterface::class);
    $environmentResolver->getActiveEnvironmentName()->willReturn('testing');

    $htmlExtractor = new HtmlExtractor(
      $this->createMockHttpClient($responses),
      $environmentResolver->reveal(),
    );

    return new TextPipeline(
      $htmlExtractor,
      new HtmlCleaner(
        $this->stubIgnoredClassesConfigFactory([]),
        $this->stubIgnoredClassesSettings(),
      ),
      new ContentChunker(),
      new ChunkAnnotator(),
    );
  }

}
