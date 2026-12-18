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

The `helfi_ai` module can guess which Helsinki district (kaupunginosa, 1–59) a node translation concerns. The guess runs in a background queue and is stored in the table `helfi_ai_district`; the node is never saved.

1. `dev/place-relevance` gives the probability that the text concerns a specific place. Below 0.4 (`DistrictGuesser::THRESHOLD`) there is no district.
2. `dev/place-mentions` lists the places the text mentions: addresses, streets, blocks, property IDs, detailed plans, district names and named places.
3. The districts of those places are looked up from the city's registers on `kartta.hel.fi`, and one district is elected from them. The AI never picks the district itself.

### Opting in

Nothing is guessed until a module subscribes to `\Drupal\helfi_ai\Event\DistrictGuessInputEvent` and sets the text. The subscriber decides which content is guessed: content it gives no text is never queued. For example, to guess only articles:

```php
public function onInput(DistrictGuessInputEvent $event): void {
  $node = $event->entity;
  if ($node->bundle() === 'article') {
    $event->text = $node->label() . "\n\n" . strip_tags((string) $node->get('body')->value);
  }
}
```

The subscriber runs on every node save, so return early for other content. The event is dispatched only for translations anonymous users can view. Reading field values does not check access, so leave out parts the public does not see. No text means no guess and removes an earlier one.

### Running the queue

Saving a node queues the translations whose text differs from the last guess in `helfi_ai_district_guess`, and those that lost their text so that their district is removed. A guess can take up to a minute, so the queue is not run by cron: run `drush queue:run helfi_ai_district_guess --lease-time=600` in a loop script like the other queue scripts in `docker/openshift/crons/`.

A translation whose text and `DistrictGuesser::VERSION` are unchanged is skipped without an API call. Failures are logged as warnings. HTTP 401/403/404 suspend the run, errors caused by the text (HTTP 400/413/422) store no district until the text changes, and other errors retry the item after 10 minutes.

### Reading the result

`$node->get('district')->value` gives the district number of that translation, or NULL. Field access is denied, so the field is not on forms, JSON:API or Views. To search by district, add the node property `district` (integer) to a Search API index; a changed guess marks the translation for reindexing. Guesses can be wrong, so present them as such, e.g. "probably concerns …".

### Drush

`drush helfi:ai:district-guess` queues the node translations whose guess is missing or outdated, e.g. for a backfill: `--bundle=article,page`, `--langcode=fi`. It applies the same rule as saving, so running it again queues only what changed. A translation that is unpublished loses its guess, so publishing it again guesses it again.
