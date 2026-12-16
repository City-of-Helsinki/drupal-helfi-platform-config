# AI

The `helfi_ai` module's tone check, AI summary, SEO title suggestions and district guess use the [Helfi Text Services](#helfi-text-services) API at `https://helfi-text-services.azurewebsites.net/api` (`TextServicesClient::BASE_URL`).

## Helfi Text Services

Helfi Text Services is the city's own text processing API. Its prompts, models and model settings are managed in the API's admin UI, not in Drupal.

| Service | Path | Used by |
|---|---|---|
| Tone of voice | `v1/tone-of-voice` | Tone check |
| Summarization | `v1/summarization` | AI summary |
| SEO title suggestions | `v1/seo-title-suggestions` | SEO title suggestions |
| Place relevance (Decision service) | `dev/place-relevance` | District guess |
| Place mentions | `dev/place-mentions` | District guess |

Every request sends the content's language as `content_language`, so the response is in the same language as the content. Decision services (`Service::isDecision()`) reject that field, so it is left out for them.

Structured results are requested with `response_format: json_structure` and a JSON schema; the API returns the validated object in `data` (`TextServicesResponse::$data`), and plain text in `text`.

The AI summary and the tone check are streamed. For the summary, the widget's AJAX callback returns the page text, and the browser streams the summary from `/helfi-ai/summary` into the summary editor, showing each item as soon as it is complete. For the tone check, the CKEditor plugin streams the rewrite from `/helfi-ai/tone-check` into the dialog's Suggested tab, and shows the comparison and Replace once it is complete.

The API base URL and the service paths are defined in code (`\Drupal\helfi_ai\TextServices\TextServicesClient` and `\Drupal\helfi_ai\TextServices\Service`). The only configuration is the API key, `helfi_ai.settings:text_services.api_key`. The platform `settings.php` reads it from the `HELFI_TEXT_API_KEY` environment variable:

```php
if ($helfi_text_api_key = getenv('HELFI_TEXT_API_KEY')) {
  $config['helfi_ai.settings']['text_services']['api_key'] = $helfi_text_api_key;
}
```

For local development, set it in `public/sites/default/local.settings.php` (gitignored) and run `drush cr`:

```php
$config['helfi_ai.settings']['text_services']['api_key'] = 'YOUR_API_KEY';
```

The key is never exported with configuration. Note that `drush config:get helfi_ai.settings --include-overridden` prints it.

### Using the API in code

```php
use Drupal\helfi_ai\TextServices\Service;
use Drupal\helfi_ai\TextServices\TextServicesClientInterface;
use Drupal\helfi_ai\TextServices\TextServicesRequest;

$client = \Drupal::service(TextServicesClientInterface::class);
$response = $client->send(new TextServicesRequest(Service::Tone, '<p>Text to rewrite</p>', 'fi'));
$text = $response->text;

// Streamed: 'start', 'delta' (the text in parts, for showing progress) and
// 'done' (the final response) events.
foreach ($client->stream(new TextServicesRequest(Service::Tone, '<p>Text to rewrite</p>', 'fi')) as $event) {
  if ($event['event'] === 'done') {
    $text = $event['data']['text'];
  }
}
```

Failed requests throw `\Drupal\helfi_ai\TextServices\TextServicesException`, with the HTTP status as the exception code. The API accepts at most 30 000 characters of text.

## SEO title suggestions

The `helfi_ai` module adds an AI **Suggest a title** button next to the node title field. It builds the unsaved node from the current form values, strips it to plain text, and asks [Helfi Text Services](#helfi-text-services) for up to three title candidates, shown in a modal for the editor to pick from. The chosen title fills the title field and can still be edited before saving.

| Aspect | Value |
|---|---|
| Service | `v1/seo-title-suggestions` |
| Permission | `use helfi ai title suggestion` (granted to `admin`, `editor`, `content_producer`) |
| Content types | `helfi_ai.settings:seo_title_bundles` (defaults to `page`) |

The content types offering the button are read from configuration, so an instance can adjust them by overriding `seo_title_bundles` — no code change required.

## District guess

The `helfi_ai` module can guess which Helsinki district (kaupunginosa, numbers 1–59) a piece of content concerns. The guess is made in the background and stored apart from the content, so it never saves the node and never interrupts an editor.

1. **Relevance.** [Helfi Text Services](#helfi-text-services) `dev/place-relevance` gives the probability that the content concerns a specific place. Below `helfi_ai.settings:district_guess.threshold` (0.4) the result is empty and nothing more is sent.
2. **Place mentions.** `dev/place-mentions` lists the places the text mentions: addresses, streets, district names and numbers, blocks, property IDs, detailed plans and named places.
3. **Districts from the registers.** The districts are looked up from the city's open registers on `kartta.hel.fi` (address, block, plan and name registers). The AI never decides the district itself. One district is elected: specific mentions (address, block, property ID, plan, district) outweigh streets and names, and a street in several districts votes for the one the other mentions agree on.

The result is one district per entity translation, or none.

### Opting in

Nothing is guessed until a module subscribes to `\Drupal\helfi_ai\Event\DistrictGuessInputEvent` and sets the text to guess from. The subscriber decides which content is guessed:

```php
use Drupal\helfi_ai\Event\DistrictGuessInputEvent;
use Drupal\node\NodeInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final class NoticeDistrictInput implements EventSubscriberInterface {

  public static function getSubscribedEvents(): array {
    return [DistrictGuessInputEvent::class => 'onInput'];
  }

  public function onInput(DistrictGuessInputEvent $event): void {
    $node = $event->entity;
    if (!$node instanceof NodeInterface || $node->bundle() !== 'article') {
      return;
    }
    $event->setText($node->label() . "\n\n" . strip_tags((string) $node->get('field_lead_in')->value));
  }

}
```

The subscriber's contract:

- It is called in the queue worker, **as the anonymous user**, right before the text is sent. Setting no text (or an empty text) means the translation is not guessed, and its earlier guess is cleared.
- Translations that anonymous users cannot view (e.g. unpublished ones) are skipped before the event, like translations without text. Reading field values does not check access, so the subscriber must still leave out confidential or hidden parts.
- Build the same text from the same content every time. Only a changed text is guessed again, so dates, counters or other changing output would cause a new guess (and its token cost) on every save.
- Remove parts that only add noise, such as the appeal instructions of a decision.
- Texts over 30 000 characters are cut. The module never logs the text or stores it whole; the stored guess keeps the place mentions it was based on, as written, in `helfi_ai_district_guess.data`.

### When guesses are made

- Saving a node marks its changed translations (and any translation not handled yet) as waiting. Drafts that are not the default revision are skipped. Nothing else happens during the save.
- `drush cron` moves up to 50 waiting translations to the queue `Drupal\helfi_ai\Plugin\QueueWorker\DistrictGuessQueueWorker`.
- The queue worker guesses them. A guess takes about 5–60 seconds, so the worker does not run on cron. Run it with a loop script, e.g. `docker/openshift/crons/district-guess-queue.sh`:

  ```bash
  #!/bin/bash

  source /init.sh

  if ! is_drupal_module_enabled "helfi_ai"; then
    exit 0
  fi

  while true
  do
    drush queue:run 'Drupal\helfi_ai\Plugin\QueueWorker\DistrictGuessQueueWorker' --time-limit=600 --lease-time=600
    # Sleep for 5 minutes.
    sleep 300
  done
  ```

  `--lease-time=600` is required: with Drush's default 30-second lease, a second runner could take an item that is still being guessed, and the tokens would be spent twice.
- A guess is stored only if the translation has not been saved again in the meantime; otherwise it is discarded and the new text is guessed.
- A translation that is not guessed keeps an empty, finished row, so saving it again queues it only when its content has changed.
- Each guess that the queue worker starts counts as an attempt. Failures are retried by later cron runs after 15, 30, 60 and 120 minutes. After 5 attempts the translation is marked failed and keeps its previous guess, until its text changes or it is retried with `--failed`. An error caused by the text itself (HTTP 400, 413 or 422) marks it failed at once.
- A missing or invalid API key stops the queue run without counting an attempt; the translation is guessed on a later run.

Locally: `drush cron && drush queue:run 'Drupal\helfi_ai\Plugin\QueueWorker\DistrictGuessQueueWorker' --lease-time=600`.

### Reading the result

- In code: `$node->get('district')->value` gives the district number of that translation, or NULL. The computed field reads the table `helfi_ai_district_guess`. It is not shown on forms or pages, and field access is denied, so it is not exposed in JSON:API or REST.
- The full guess (relevance, every mention and the register it was resolved from) is stored as JSON in the `data` column of `helfi_ai_district_guess`. `DistrictGuessRepository::load($entityType, $id, $langcode)` returns the district and the processing state.
- Search API: add the property `district` (integer) of the node datasource to an index. When a guess changes, only that translation is marked for reindexing, and only on indexes that contain the field.
- `\Drupal\helfi_ai\District\Districts` has the district names in Finnish and Swedish.

Guesses can be wrong. Show them with that in mind, e.g. as "concerns probably …". Names that are not in the city's name register (e.g. Hakaniemi, Keskusta) are not resolved.

### Commands

| Command | Purpose |
|---|---|
| `drush helfi:ai:district-guess` | Marks translations as waiting: a backfill (`--bundle`, `--nid`, `--langcode`, `--since=2025-01-01`), recomputing guesses made with an older version (`--outdated`), retrying failed ones (`--failed`), guessing unchanged text again (`--force`, e.g. after a threshold change). `--outdated` and `--failed` cannot be combined with `--bundle`, `--nid` or `--since`. `--dry-run` only counts, `--limit=N` caps the number. Cron and the queue runner do the guessing. |

### Costs

Token usage is monitored in Text Services. As an estimate, one guess uses about 0.25k tokens plus the text for the relevance check, and about 2.9k tokens plus the text for the place mentions, which are only requested when the relevance check passes. A short notice of about 400 tokens therefore costs about 4k input tokens. Plan a backfill with `--dry-run` and `--limit` first.
