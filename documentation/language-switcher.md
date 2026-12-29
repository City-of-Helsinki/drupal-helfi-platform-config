# Language switcher

`Drupal\helfi_platform_config\Hook\LanguageSwitcherHooks` decides what each link in the language switcher is. The `hdbt` and `hdbt_admin` themes only render the result.

1. `hook_language_switch_links_alter()` checks the current page and marks the links. It runs before other modules.
2. Other modules can change the links in their own `hook_language_switch_links_alter()`.
3. `hook_preprocess_links__language_block()` resolves the final state for the template.

## Changing links in a project

Set these keys in your own `hook_language_switch_links_alter()`:

| Key | Description |
|---|---|
| `#untranslated` | `TRUE` if the page is not available in the language, `FALSE` if it is. |
| `url` | The URL of the link. |

A link to a missing translation keeps its `url`. Links to unpublished translations, and all links on 401, 403 and 404 pages, are changed to `<nolink>`, because core removes links the user cannot access.

## Template variables

Each item in `links` has these variables in `links--language-block.html.twig`:

| Variable | Description |
|---|---|
| `langcode` | The language code. |
| `is_alternative` | `TRUE` if the language is not one of the primary languages. |
| `state` | `current`, `link` or `untranslated`. |
| `toast` | `text`, `link_title`, `link_url` and `close_label`. Only for untranslated primary languages. |

The toast is always in the language of the link, not in the language of the page. That is why its texts are not interface translations.
