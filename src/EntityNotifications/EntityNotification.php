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
      $type,
    ]);
  }

}
