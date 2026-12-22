<?php

declare(strict_types=1);

namespace Drupal\helfi_platform_config\EntityNotifications;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityChangedInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * A notification shown for a content entity.
 */
final readonly class EntityNotification {

  /**
   * Identifier which allows hiding the notification.
   */
  public string $identifier;

  /**
   * Constructs a new instance.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity,
   *   The entity.
   * @param string $type
   *   The notification type.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|string $label
   *   The link text.
   * @param \Drupal\Core\Url $url
   *   The link URL. Classes for the link can be set in the 'attributes'
   *   option.
   * @param string|null $icon
   *   The hdbt icon shown before the link, or NULL to show none, for example
   *   when a link class provides its own icon.
   */
  public function __construct(
    ContentEntityInterface $entity,
    string $type,
    public TranslatableMarkup|string $label,
    public Url $url,
    public ?string $icon = 'info-circle-fill',
  ) {
    $changed = $entity instanceof EntityChangedInterface ? $entity->getChangedTime() : 0;
    $this->identifier = implode(':', [
      $entity->getEntityTypeId(),
      $entity->id(),
      $entity->language()->getId(),
      $changed,
      $type
    ]);
  }

}
