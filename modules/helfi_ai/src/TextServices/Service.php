<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\TextServices;

/**
 * Helfi Text Services API services, as paths relative to the API base URL.
 */
enum Service: string {

  // Rewrites content in the hel.fi tone of voice.
  case Tone = 'v1/tone-of-voice';

  // Summarizes content into key points.
  case Summarize = 'v1/summarization';

  // Suggests SEO-friendly page titles.
  case SeoTitles = 'v1/seo-title-suggestions';

  // Gives the probability that content concerns a specific place (Decision).
  case PlaceRelevance = 'dev/place-relevance';

  // Extracts the place mentions of content as structured data.
  case PlaceMentions = 'dev/place-mentions';

  /**
   * Checks whether the service is a Decision service.
   *
   * Decision services answer questions set in the service configuration and
   * accept only the text: content_language is rejected with HTTP 400.
   *
   * @return bool
   *   TRUE for a Decision service.
   */
  public function isDecision(): bool {
    return $this === self::PlaceRelevance;
  }

}
