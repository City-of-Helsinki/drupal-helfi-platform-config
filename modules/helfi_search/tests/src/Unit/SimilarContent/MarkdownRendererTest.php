<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_search\Unit\SimilarContent;

use Drupal\helfi_search\SimilarContent\MarkdownRenderer;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the similar content markdown renderer.
 */
#[Group('helfi_search')]
class MarkdownRendererTest extends UnitTestCase {

  /**
   * Tests that blocks are rendered as HTML.
   */
  public function testBlocks(): void {
    $markdown = <<<'MARKDOWN'
      # Page title

      First line
      second line.

      ## Section
      - First item
      - Second item
        continues here

      1. One
      2. Two

      ---
      MARKDOWN;

    $this->assertSame(implode("\n", [
      '<p>First line second line.</p>',
      '<h4>Section</h4>',
      '<ul><li>First item</li><li>Second item continues here</li></ul>',
      '<ol><li>One</li><li>Two</li></ol>',
      '<hr>',
    ]), MarkdownRenderer::render($markdown));
  }

  /**
   * Tests that inline formatting is rendered as HTML.
   */
  public function testInline(): void {
    $this->assertSame(
      '<p><strong>Bold</strong>, <em>italic</em>, <code>code</code> and 1. not a list.</p>',
      MarkdownRenderer::render('**Bold**, *italic*, `code` and 1\. not a list.'),
    );
  }

  /**
   * Tests that only absolute links are rendered as links.
   */
  public function testLinks(): void {
    $this->assertSame(
      '<p><a href="https://www.hel.fi/fi?a=1&amp;b=2" target="_blank">External</a> and Internal</p>',
      MarkdownRenderer::render('[External](https://www.hel.fi/fi?a=1&b=2) and [Internal](/fi/page)'),
    );
  }

  /**
   * Tests that HTML and unsafe links are escaped.
   */
  public function testEscapesHtml(): void {
    $this->assertSame(
      '<p>&lt;script&gt;alert(1)&lt;/script&gt; Click</p>',
      MarkdownRenderer::render('<script>alert(1)</script> [Click](javascript:void)'),
    );
  }

}
