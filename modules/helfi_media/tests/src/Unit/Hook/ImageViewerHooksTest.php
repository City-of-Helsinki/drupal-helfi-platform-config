<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_media\Unit\Hook;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\file\FileInterface;
use Drupal\helfi_api_base\Environment\ActiveProjectRoles;
use Drupal\helfi_api_base\Environment\EnvironmentResolverException;
use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_api_base\Environment\ProjectMetadata;
use Drupal\helfi_api_base\Environment\ProjectRoleEnum;
use Drupal\helfi_media\Hook\ImageViewerHooks;
use Drupal\image\ImageStyleInterface;
use Drupal\image\Plugin\Field\FieldType\ImageItem;
use Drupal\media\MediaInterface;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Test the image viewer hooks.
 */
#[Group('helfi_media')]
#[CoversClass(ImageViewerHooks::class)]
class ImageViewerHooksTest extends UnitTestCase {

  /**
   * Build the hooks with a mocked environment.
   *
   * @param string|null $environment
   *   The active environment name.
   * @param bool $core
   *   Whether the project has the core role.
   *
   * @return \Drupal\helfi_media\Hook\ImageViewerHooks
   *   The hooks under test.
   */
  private function createHooks(?string $environment = 'test', bool $core = TRUE): ImageViewerHooks {
    $environmentResolver = $this->createMock(EnvironmentResolverInterface::class);

    if ($environment === NULL) {
      $environmentResolver->method('getActiveEnvironmentName')->willThrowException(new EnvironmentResolverException());
    }
    else {
      $environmentResolver->method('getActiveEnvironmentName')->willReturn($environment);
    }
    $environmentResolver->method('getActiveProject')->willReturn(new Project(
      'test',
      new ProjectMetadata('https://github.com/City-of-Helsinki/test'),
      roles: $core ? [ProjectRoleEnum::Core] : [],
    ));

    $style = $this->createMock(ImageStyleInterface::class);
    $style->method('buildUrl')->willReturn('https://example.com/image.jpg');
    $style->method('getCacheTags')->willReturn(['config:image.style.orig_3840w_3840h']);

    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->with('orig_3840w_3840h')->willReturn($style);

    $entityTypeManager = $this->createMock(EntityTypeManagerInterface::class);
    $entityTypeManager->method('getStorage')->with('image_style')->willReturn($storage);

    return new ImageViewerHooks(
      $entityTypeManager,
      new ActiveProjectRoles($environmentResolver),
      $environmentResolver,
    );
  }

  /**
   * Build the template variables of a paragraph with a media image.
   *
   * @param string $bundle
   *   The paragraph bundle.
   * @param string $field
   *   The media image field of the paragraph.
   *
   * @return array<string, mixed>
   *   The template variables.
   */
  private function createVariables(string $bundle = 'image', string $field = 'field_image'): array {
    $file = $this->createMock(FileInterface::class);
    $file->method('getFileUri')->willReturn('public://image.jpg');

    $item = $this->createMock(ImageItem::class);
    $item->method('__get')->with('entity')->willReturn($file);
    $item->method('getValue')->willReturn(['alt' => 'Alt text', 'width' => 800, 'height' => 600]);

    $images = $this->createMock(FieldItemListInterface::class);
    $images->method('isEmpty')->willReturn(FALSE);
    $images->method('first')->willReturn($item);

    $media = $this->createMock(MediaInterface::class);
    $media->method('hasField')->with('field_media_image')->willReturn(TRUE);
    $media->method('get')->with('field_media_image')->willReturn($images);
    $media->method('hasTranslation')->willReturn(FALSE);

    $reference = $this->createMock(FieldItemList::class);
    $reference->method('__get')->with('entity')->willReturn($media);

    $paragraph = $this->createMock(ParagraphInterface::class);
    $paragraph->method('bundle')->willReturn($bundle);
    $paragraph->method('hasField')->with($field)->willReturn(TRUE);
    $paragraph->method('get')->with($field)->willReturn($reference);

    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('fi');

    return ['paragraph' => $paragraph, 'language' => $language];
  }

  /**
   * The image viewer is added to image and image gallery item paragraphs.
   */
  #[DataProvider('bundleProvider')]
  public function testImageViewerIsAdded(string $bundle, string $field): void {
    $variables = $this->createVariables($bundle, $field);
    $this->createHooks()->preprocessParagraph($variables);

    $this->assertSame([
      'src' => 'https://example.com/image.jpg',
      'width' => 800,
      'height' => 600,
      'alt' => 'Alt text',
    ], $variables['image_viewer'], 'Image viewer data matches the image.');
    $this->assertContains('helfi_platform_config/image_viewer', $variables['#attached']['library'], 'Image viewer library is attached.');
  }

  /**
   * Data provider for the paragraph bundles with the image viewer.
   *
   * @return array<string, array{0: string, 1: string}>
   *   The paragraph bundle and its media image field.
   */
  public static function bundleProvider(): array {
    return [
      'image' => ['image', 'field_image'],
      'image gallery item' => ['image_gallery_item', 'field_gallery_image'],
    ];
  }

  /**
   * The image viewer is not added to other paragraphs.
   */
  public function testImageViewerIsNotAddedToOtherParagraphs(): void {
    $variables = $this->createVariables('text', 'field_image');
    $this->createHooks()->preprocessParagraph($variables);

    $this->assertArrayNotHasKey('image_viewer', $variables, 'Image viewer is not added.');
  }

  /**
   * The image viewer is added only on core sites in the enabled environments.
   *
   * @todo UHF-13967 Remove when image viewer will be released.
   */
  #[DataProvider('environmentProvider')]
  public function testImageViewerVisibilityPerEnvironment(?string $environment, bool $core, bool $expected): void {
    $variables = $this->createVariables();
    $this->createHooks($environment, $core)->preprocessParagraph($variables);

    $this->assertSame($expected, isset($variables['image_viewer']), 'Image viewer visibility matches the environment.');
  }

  /**
   * Data provider for environment visibility.
   *
   * @return array<string, array{0: ?string, 1: bool, 2: bool}>
   *   The environment, core role and expected visibility.
   *
   * @todo UHF-13967 Remove when image viewer will be released.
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
