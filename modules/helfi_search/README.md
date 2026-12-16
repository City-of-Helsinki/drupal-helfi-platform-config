# Helfi Search

Drupal module that converts content entities into vector embeddings for semantic search. Integrates with Search API and Elasticsearch.

## Text Pipeline

The text pipeline converts Drupal entities into embedding-ready text. It is orchestrated by `TextPipeline::process()`, which passes each entity through six stages:

```mermaid
flowchart TD
    Entity --> HtmlExtractor
    HtmlExtractor -- "Fetches the entity's canonical URL via HTTP" --> HtmlCleaner
    HtmlCleaner -- "Strips non-content elements from the HTML" --> MarkdownConverter
    MarkdownConverter -- "Converts clean HTML to Markdown" --> TextNormalizer
    TextNormalizer -- "Whitespace normalization" --> ContentChunker
    ContentChunker -- "Splits long content into overlapping chunks" --> ChunkAnnotator
    ChunkAnnotator -- "Merges short chunks and annotates with snippet/fragment" --> EmbeddingsModelInterface
    EmbeddingsModelInterface -- "Converts chunks to vectors" --> Vectors
```

## Configuration

`deboost_bundles`, `deboost_factor`, and `similarity` are added to `config_ignore` by `ConfigIgnoreHook`, so they can be tuned on a running site.

| Key               | Type            | Description                                                                                                                                     |
|-------------------|-----------------|-------------------------------------------------------------------------------------------------------------------------------------------------|
| `deboost_bundles` | list of strings | Entity bundles whose KNN scores are multiplied by `deboost_factor` so they rank lower.                                                          |
| `deboost_factor`  | float (0.0–1.0) | Multiplier applied to de-boosted bundle scores. `1.0` disables the effect; `0.5` halves KNN scores.                                             |
| `similarity`      | float (0.0–1.0) | Cosine-similarity passed to the KNN query. Hits below it are dropped. Elasticsearch calculates the document `_score` as `(similarity + 1) / 2`. |
| `ignored_classes` | list of strings | CSS classes whose elements `HtmlCleaner` strips before Markdown conversion.                                                                     |

Set value with drush:

```sh
drush config:set helfi_search.settings similarity 0.4
drush config:set helfi_search.settings deboost_factor 0.85
drush config:set --input-format=yaml helfi_search.settings ignored_classes '[is-hidden, visually-hidden, new-class]'
drush config:set --input-format=yaml helfi_search.settings deboost_bundles '[news_article, news_item, some_bundle]'
```

### Per-site additions to `ignored_classes`

The `ignored_classes` list is shared across every site that imports the same config. When a single site needs to strip an extra CSS class without polluting the shared list, declare it in `all.settings.php`:

```php
// settings.php
$settings['helfi_search_additional_ignored_classes'] = [
  'policymaker-members',
];
```

## Recommended content

The "Recommended content" block shows content related to the current page. Recommendations come from the `embeddings` index, which is hosted by the etusivu instance.

### Bundles

Bundles opt in to recommendations with `hook_helfi_recommendation_settings_bundles()`. The opted-in bundles get the `recommendation_settings` field and can be recommended on other pages.

```php
#[Hook('helfi_recommendation_settings_bundles')]
public static function recommendationSettingsBundles(): array {
  return [
    new RecommendationSettingsBundle('node', 'page'),
    new RecommendationSettingsBundle(
      'node',
      'news_item',
      // Editors cannot change these.
      instances: [Project::ETUSIVU],
      contentTypes: ['node' => ['news_article', 'news_item']],
      // Only recent news are recommended.
      recommendedForDays: 365,
      showPublishDate: TRUE,
    ),
  ];
}
```

### Editor settings

Editors control the recommendations per entity with the "Automatically recommended content" field:

* Whether the page is recommended on other pages. This is indexed as the `recommendable` field.
* Whether the block is shown on the page.
* The instances and the content types that the recommendations come from, unless the bundle fixes them.

### Block visibility

The block is shown by default. The default for entities without a saved value can be changed per instance with a State API variable:

```shell
drush sset helfi_search.recommendations_default_show_block 0
```
