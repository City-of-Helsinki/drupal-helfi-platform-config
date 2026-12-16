<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

/**
 * Whether the content is about a mentioned place or only refers to it.
 */
enum MentionRole: string {

  // The content concerns this place.
  case Subject = 'subject';

  // The place is mentioned in passing, e.g. as an office address.
  case Incidental = 'incidental';

}
