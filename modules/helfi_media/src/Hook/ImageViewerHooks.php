<?php

declare(strict_types=1);

namespace Drupal\helfi_media\Hook;

use Drupal\Core\Cache\Cache;
use Drupal\Core\DependencyInjection\AutowireTrait;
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
 * Adds the image viewer to image paragraphs.
 */
final class ImageViewerHooks {

  use AutowireTrait;

  /**
   * Environments where the image viewer is enabled.
   *
   * @todo UHF-13964 Remove when the image viewer is enabled in production.
   */
  private const array ENABLED_ENVIRONMENTS = [
    EnvironmentEnum::Local,
    EnvironmentEnum::Test,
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
   * @todo UHF-13964 Remove when the image viewer is enabled in production.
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

    if (
      !$paragraph instanceof ParagraphInterface ||
      $paragraph->bundle() !== 'image' ||
      !$paragraph->hasField('field_image') ||
      !$this->isEnabled()
    ) {
      return;
    }

    $media = $paragraph->get('field_image')->entity;
    $style = $this->entityTypeManager->getStorage('image_style')->load('orig_3840w_3840h');

    if (
      !$media instanceof MediaInterface ||
      !$style instanceof ImageStyleInterface ||
      !$media->hasField('field_media_image') ||
      $media->get('field_media_image')->isEmpty()
    ) {
      return;
    }

    $langcode = $variables['language']->getId();
    if ($media->hasTranslation($langcode)) {
      $media = $media->getTranslation($langcode);
    }

    /** @var \Drupal\image\Plugin\Field\FieldType\ImageItem $item */
    $item = $media->get('field_media_image')->first();
    $uri = $item->entity?->getFileUri();

    if (!$uri) {
      return;
    }

    $values = $item->getValue();
    $dimensions = ['width' => $values['width'] ?? NULL, 'height' => $values['height'] ?? NULL];
    $style->transformDimensions($dimensions, $uri);

    $variables['image_viewer'] = [
      'src' => $style->buildUrl($uri),
      'width' => $dimensions['width'],
      'height' => $dimensions['height'],
      'alt' => $values['alt'] ?? '',
    ];
    $variables['#attached']['library'][] = 'helfi_platform_config/image_viewer';
    $variables['#cache']['tags'] = Cache::mergeTags(
      $variables['#cache']['tags'] ?? [],
      $style->getCacheTags()
    );
  }

}
