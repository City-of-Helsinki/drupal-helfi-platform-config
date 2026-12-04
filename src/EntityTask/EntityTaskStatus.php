<?php

declare(strict_types=1);

namespace Drupal\helfi_platform_config\EntityTask;

/**
 * The status of an entity task.
 */
enum EntityTaskStatus: string {

  case Pending = 'pending';
  case Done = 'done';

}
