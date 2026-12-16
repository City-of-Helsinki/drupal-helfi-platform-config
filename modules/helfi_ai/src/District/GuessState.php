<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

/**
 * The processing state of a district guess.
 */
enum GuessState: string {

  // Waiting to be guessed.
  case Pending = 'pending';

  // Claimed by cron and queued for guessing.
  case Processing = 'processing';

  // Guessed, unchanged since the last guess, or not to be guessed.
  case Ready = 'ready';

  // Failed permanently for the current text.
  case Failed = 'failed';

}
