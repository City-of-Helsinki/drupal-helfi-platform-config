<?php

declare(strict_types=1);

namespace Drupal\helfi_search\Pipeline;

/**
 * Exception thrown when an entity's canonical URL redirects elsewhere.
 */
class RedirectException extends PipelineException {
}
