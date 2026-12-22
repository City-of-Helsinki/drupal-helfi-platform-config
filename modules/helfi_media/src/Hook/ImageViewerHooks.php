<?php

declare(strict_types=1);

namespace Drupal\helfi_media\Hook;

use Drupal\Core\Cache\Cache;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\helfi_api_base\Environment\ActiveProjectRoles;
use Drupal\helfi_api_base\Environment\EnvironmentEnum;
use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Drupal\helfi_api_base\Environment\ProjectRoleEnum;
use Drupal\image\ImageStyleInterface;
use Drupal\media\MediaInterface;
use Drupal\paragraphs\ParagraphInterface;

/**
 * Adds the image viewer to image and image gallery paragraphs.
 */
final class ImageViewerHooks {

  use AutowireTrait;

  /**
   * Environments where the image viewer is enabled.
   *
   * @todo UHF-13967 Remove when image viewer will be released.
   */
  private const array ENABLED_ENVIRONMENTS = [
    EnvironmentEnum::Local,
    EnvironmentEnum::Test,
  ];

  /**
   * Media image fields of the paragraph bundles with the image viewer.
   */
  private const array IMAGE_FIELDS = [
    'image' => 'field_image',
    'image_gallery_item' => 'field_gallery_image',
  ];

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ActiveProjectRoles $projectRoles,
    private readonly EnvironmentResolverInterface $environmentResolver,
  ) {
  }

  /**
   * Checks if the image viewer is enabled for the active site and environment.
   *
   * @return bool
   *   TRUE if the image viewer is enabled.
   *
   * @todo UHF-13967 Remove when image viewer will be released.
   */
  private function isEnabled(): bool {
    if (!$this->projectRoles->hasRole(ProjectRoleEnum::Core)) {
      return FALSE;
    }

    try {
      $environment = EnvironmentEnum::tryFrom($this->environmentResolver->getActiveEnvironmentName());

      return in_array($environment, self::ENABLED_ENVIRONMENTS, TRUE);
    }
    catch (\InvalidArgumentException) {
      return FALSE;
    }
  }

  /**
   * Implements hook_preprocess_HOOK() for paragraph.
   *
   * @param array<string, mixed> $variables
   *   The template variables.
   */
  #[Hook('preprocess_paragraph')]
  public function preprocessParagraph(array &$variables): void {
    $paragraph = $variables['paragraph'] ?? NULL;

    if (!$paragraph instanceof ParagraphInterface) {
      return;
    }

    $field = self::IMAGE_FIELDS[$paragraph->bundle()] ?? NULL;

    if (!$field || !$paragraph->hasField($field) || !$this->isEnabled()) {
      return;
    }

    $style = $this->entityTypeManager->getStorage('image_style')->load('orig_3840w_3840h');

    if (!$style instanceof ImageStyleInterface) {
      return;
    }

    $imageViewer = $this->buildImageViewer(
      $paragraph->get($field)->entity,
      $style,
      $variables['language']->getId(),
    );

    if (!$imageViewer) {
      return;
    }

    $variables['image_viewer'] = $imageViewer;
    $variables['#attached']['library'][] = 'helfi_platform_config/image_viewer';
    $variables['#cache']['tags'] = Cache::mergeTags(
      $variables['#cache']['tags'] ?? [],
      $style->getCacheTags()
    );
  }

  /**
   * Builds the image viewer data for a media image.
   *
   * @param \Drupal\Core\Entity\EntityInterface|null $media
   *   The referenced media entity.
   * @param \Drupal\image\ImageStyleInterface $style
   *   The image style of the large image.
   * @param string $langcode
   *   The language code of the page.
   *
   * @return array<string, mixed>|null
   *   The image viewer data or NULL if the media has no image.
   */
  private function buildImageViewer(?EntityInterface $media, ImageStyleInterface $style, string $langcode): ?array {
    if (
      !$media instanceof MediaInterface ||
      !$media->hasField('field_media_image') ||
      $media->get('field_media_image')->isEmpty()
    ) {
      return NULL;
    }

    if ($media->hasTranslation($langcode)) {
      $media = $media->getTranslation($langcode);
    }

    /** @var \Drupal\image\Plugin\Field\FieldType\ImageItem $item */
    $item = $media->get('field_media_image')->first();
    $uri = $item->entity?->getFileUri();

    if (!$uri) {
      return NULL;
    }

    $values = $item->getValue();
    $dimensions = ['width' => $values['width'] ?? NULL, 'height' => $values['height'] ?? NULL];
    $style->transformDimensions($dimensions, $uri);

    return [
      'src' => $style->buildUrl($uri),
      'width' => $dimensions['width'],
      'height' => $dimensions['height'],
      'alt' => $values['alt'] ?? '',
    ];
  }

}
