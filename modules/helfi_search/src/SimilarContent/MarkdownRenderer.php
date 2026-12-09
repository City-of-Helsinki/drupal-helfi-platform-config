<?php

declare(strict_types=1);

namespace Drupal\helfi_search\SimilarContent;

use Drupal\Component\Utility\Html;
use Drupal\Component\Utility\UrlHelper;

/**
 * Renders the stored page markdown as HTML.
 *
 * @internal
 *   Supports the markdown produced by
 *   \Drupal\helfi_search\Pipeline\MarkdownConverter.
 */
final class MarkdownRenderer {

  /**
   * Rendered HTML blocks.
   *
   * @var string[]
   */
  private array $blocks = [];

  /**
   * Lines of the open paragraph.
   *
   * @var string[]
   */
  private array $paragraph = [];

  /**
   * Items of the open list.
   *
   * @var string[]
   */
  private array $items = [];

  /**
   * Tag of the open list.
   */
  private string $listTag = 'ul';

  /**
   * Renders markdown as HTML.
   *
   * @param string $markdown
   *   The markdown.
   *
   * @return string
   *   The HTML.
   */
  public static function render(string $markdown): string {
    $renderer = new self();

    foreach (preg_split('/\R/u', $markdown) ?: [] as $line) {
      $renderer->addLine($line);
    }
    $renderer->closeBlocks();

    return implode("\n", $renderer->blocks);
  }

  /**
   * Adds one markdown line.
   */
  private function addLine(string $line): void {
    $line = rtrim($line);

    if (trim($line) === '') {
      $this->closeBlocks();
      return;
    }

    if (preg_match('/^(#{1,6})\s+(.*)$/u', $line, $matches)) {
      $this->closeBlocks();
      $level = strlen($matches[1]);

      // Skip the page title shown in the card header.
      if ($level > 1) {
        $tag = 'h' . min($level + 2, 6);
        $this->blocks[] = "<$tag>" . self::inline($matches[2]) . "</$tag>";
      }
      return;
    }

    if (preg_match('/^(-{3,}|\*{3,}|_{3,})$/', $line)) {
      $this->closeBlocks();
      $this->blocks[] = '<hr>';
      return;
    }

    if (preg_match('/^\s*([-*+]|\d+[.)])\s+(.*)$/u', $line, $matches)) {
      $this->closeParagraph();
      $tag = ctype_digit($matches[1][0]) ? 'ol' : 'ul';

      if ($this->items && $tag !== $this->listTag) {
        $this->closeList();
      }
      $this->listTag = $tag;
      $this->items[] = $matches[2];
      return;
    }

    // Continue the last list item with an indented line.
    if ($this->items && preg_match('/^\s+/', $line)) {
      $this->items[array_key_last($this->items)] .= ' ' . trim($line);
      return;
    }

    $this->closeList();
    $this->paragraph[] = preg_replace('/^>\s?/', '', trim($line));
  }

  /**
   * Closes the open paragraph and list.
   */
  private function closeBlocks(): void {
    $this->closeParagraph();
    $this->closeList();
  }

  /**
   * Closes the open paragraph.
   */
  private function closeParagraph(): void {
    if (!$this->paragraph) {
      return;
    }
    $this->blocks[] = '<p>' . self::inline(implode(' ', $this->paragraph)) . '</p>';
    $this->paragraph = [];
  }

  /**
   * Closes the open list.
   */
  private function closeList(): void {
    if (!$this->items) {
      return;
    }
    $items = '';
    foreach ($this->items as $item) {
      $items .= '<li>' . self::inline($item) . '</li>';
    }
    $this->blocks[] = "<{$this->listTag}>$items</{$this->listTag}>";
    $this->items = [];
  }

  /**
   * Renders inline markdown.
   */
  private static function inline(string $text): string {
    // Keep backslash escaped characters as plain text.
    $escaped = [];
    $text = preg_replace_callback('/\\\\([\\\\`*_{}\[\]()#+\-.!>|])/u', function (array $matches) use (&$escaped): string {
      $escaped[] = $matches[1];
      return "\x1A" . (count($escaped) - 1) . "\x1A";
    }, $text);

    $text = Html::escape((string) $text);

    $text = preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/u', function (array $matches): string {
      $url = Html::decodeEntities($matches[2]);

      // Link only absolute URLs.
      if (!UrlHelper::isExternal($url)) {
        return $matches[1];
      }
      return '<a href="' . Html::escape(UrlHelper::stripDangerousProtocols($url)) . '" target="_blank">' . $matches[1] . '</a>';
    }, $text);

    $text = preg_replace('/`([^`]+)`/u', '<code>$1</code>', (string) $text);
    $text = preg_replace('/\*\*(.+?)\*\*/u', '<strong>$1</strong>', (string) $text);
    $text = preg_replace('/(?<![*\w])\*(?!\s)(.+?)(?<!\s)\*(?![*\w])/u', '<em>$1</em>', (string) $text);

    return (string) preg_replace_callback('/\x1A(\d+)\x1A/', function (array $matches) use ($escaped): string {
      return Html::escape($escaped[(int) $matches[1]]);
    }, (string) $text);
  }

}
