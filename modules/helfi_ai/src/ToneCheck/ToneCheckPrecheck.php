<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\ToneCheck;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Diff\Diff;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\helfi_api_base\Environment\ActiveProjectRoles;
use Drupal\helfi_api_base\Environment\EnvironmentEnum;
use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Drupal\helfi_api_base\Environment\Project;
use Drupal\helfi_api_base\Environment\ProjectRoleEnum;
use Drupal\helfi_platform_config\EntityTask\EntityTaskStorage;
use Drupal\node\NodeInterface;

/**
 * Flags pages for a tone check and records completed checks.
 */
class ToneCheckPrecheck {

  private const string TASK = 'tone_check';

  private const array BUNDLES = ['page'];

  private const int CHANGED_CHARACTERS_THRESHOLD = 300;

  private const int BASELINE_LIFETIME = 86400;

  private const string STALE_AFTER = '-1 year';

  /**
   * Environments where AI tone check is enabled.
   *
   * @todo UHF-13927 Remove when AI tone check is enabled in production.
   */
  private const array ENABLED_ENVIRONMENTS = [
    EnvironmentEnum::Local,
    EnvironmentEnum::Test,
  ];

  private const array TEXT_FIELD_TYPES = [
    'string_long',
    'text',
    'text_long',
    'text_with_summary',
  ];

  /**
   * Languages of the editor saves in this request, keyed by entity UUID.
   *
   * @var array<string, string>
   */
  private array $editorSaves = [];

  public function __construct(
    private readonly EntityTaskStorage $taskStorage,
    private readonly KeyValueExpirableFactoryInterface $keyValueExpirableFactory,
    private readonly TimeInterface $time,
    private readonly ActiveProjectRoles $projectRoles,
    private readonly EnvironmentResolverInterface $environmentResolver,
  ) {
  }

  /**
   * Checks if AI tone check is enabled for the active site and environment.
   *
   * @return bool
   *   TRUE if AI tone check is enabled.
   *
   * @todo UHF-13927 Remove the environment check when AI tone check is enabled in production.
   *
   * @see \Drupal\helfi_ai\Config\ToneCheckToolbarOverride::isEnabled()
   */
  public function isEnabled(): bool {
    if (
      !$this->projectRoles->hasRole(ProjectRoleEnum::Core) ||
      $this->environmentResolver->getActiveProject()->getName() !== Project::PAATOKSET
    ) {
      return FALSE;
    }

    try {
      $environment = EnvironmentEnum::tryFrom($this->environmentResolver->getActiveEnvironmentName());

      return in_array($environment, self::ENABLED_ENVIRONMENTS, TRUE);
    }
    catch (\InvalidArgumentException) {
      return FALSE;
    }
  }

  /**
   * Checks whether the tone check task applies to the node.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   *
   * @return bool
   *   TRUE if the tone check is enabled for the node's bundle.
   */
  public function applies(NodeInterface $node): bool {
    return in_array($node->bundle(), self::BUNDLES, TRUE)
      && $this->isEnabled();
  }

  /**
   * Registers a save of the node translation made through the edit form.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node translation being saved.
   */
  public function registerEditorSave(NodeInterface $node): void {
    $this->editorSaves[(string) $node->uuid()] = $node->language()->getId();
  }

  /**
   * Checks whether the tone check is pending for the node translation.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node translation.
   *
   * @return bool
   *   TRUE if the tone check is pending.
   */
  public function isPending(NodeInterface $node): bool {
    return $this->applies($node) && $this->taskStorage->isPending($node, self::TASK);
  }

  /**
   * Marks the tone check of the node translation done.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node translation.
   */
  public function complete(NodeInterface $node): void {
    $this->taskStorage->complete($node, self::TASK);
  }

  /**
   * Gets the cache tags of the node's tone check status.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   *
   * @return string[]
   *   The cache tags.
   */
  public function getCacheTags(NodeInterface $node): array {
    return $this->taskStorage->getCacheTags($node);
  }

  /**
   * Evaluates the pre-check rules if the node was saved through its form.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The saved node.
   */
  public function evaluate(NodeInterface $node): void {
    $langcode = $this->editorSaves[(string) $node->uuid()] ?? NULL;
    unset($this->editorSaves[(string) $node->uuid()]);

    if ($langcode === NULL || !$this->applies($node) || !$node->hasTranslation($langcode)) {
      return;
    }
    $translation = $node->getTranslation($langcode);

    if ($this->taskStorage->isPending($translation, self::TASK)) {
      return;
    }
    $original = $node->getOriginal();

    if (!$original instanceof NodeInterface || !$original->hasTranslation($langcode)) {
      $this->taskStorage->mark($translation, self::TASK);
      return;
    }
    $originalTranslation = $original->getTranslation($langcode);
    $lastEditorSave = $this->getLastEditorSave($originalTranslation);
    $key = $this->getBaselineKey($translation);

    if ($this->taskStorage->isCompletedSince($translation, self::TASK, $lastEditorSave)) {
      $this->getBaselineStore()->setWithExpire($key, $this->extractText($translation), self::BASELINE_LIFETIME);
      return;
    }

    if ($lastEditorSave < strtotime(self::STALE_AFTER, $this->time->getRequestTime())) {
      $this->taskStorage->mark($translation, self::TASK);
      return;
    }
    $text = $this->extractText($translation);
    $baseline = $this->getBaselineStore()->get($key);

    if (!is_string($baseline)) {
      $baseline = $this->extractText($originalTranslation);
      $this->getBaselineStore()->setWithExpire($key, $baseline, self::BASELINE_LIFETIME);
    }

    if ($this->getChangedCharacters($baseline, $text) >= self::CHANGED_CHARACTERS_THRESHOLD) {
      $this->taskStorage->mark($translation, self::TASK);
    }
  }

  /**
   * Extracts the text of the configurable text fields of an entity translation.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The entity translation.
   *
   * @return string
   *   The plain text.
   */
  public function extractText(ContentEntityInterface $entity): string {
    $langcode = $entity->language()->getId();
    $parts = [];

    foreach ($entity->getFields(FALSE) as $field) {
      $definition = $field->getFieldDefinition();

      if ($definition->getFieldStorageDefinition()->isBaseField()) {
        continue;
      }
      $type = $definition->getType();

      if (in_array($type, self::TEXT_FIELD_TYPES, TRUE)) {
        foreach ($field as $item) {
          $parts[] = strip_tags(str_replace('<', ' <', (string) $item->get('value')->getValue()));
        }
      }
      elseif ($type === 'entity_reference_revisions' && $field instanceof EntityReferenceFieldItemListInterface) {
        foreach ($field->referencedEntities() as $child) {
          if ($child instanceof ContentEntityInterface) {
            $parts[] = $this->extractText($child->hasTranslation($langcode) ? $child->getTranslation($langcode) : $child);
          }
        }
      }
    }
    return trim(implode(' ', $parts));
  }

  /**
   * Counts the characters of the changed words between two texts.
   *
   * @param string $from
   *   The earlier text.
   * @param string $to
   *   The later text.
   *
   * @return int
   *   The number of characters, without whitespace.
   */
  public function getChangedCharacters(string $from, string $to): int {
    $changed = 0;

    foreach ((new Diff($this->splitWords($from), $this->splitWords($to)))->getEdits() as $edit) {
      if ($edit->type !== 'copy') {
        $changed += max($this->countCharacters($edit->orig ?: []), $this->countCharacters($edit->closing ?: []));
      }
    }
    return $changed;
  }

  /**
   * Counts the characters of words.
   *
   * @param string[] $words
   *   The words.
   *
   * @return int
   *   The number of characters.
   */
  private function countCharacters(array $words): int {
    return array_sum(array_map(mb_strlen(...), $words));
  }

  /**
   * Gets the time of the last editor save of a translation.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $translation
   *   The translation before the current save.
   *
   * @return int
   *   The timestamp.
   */
  private function getLastEditorSave(ContentEntityInterface $translation): int {
    if ($translation->hasField('changed_at') && !$translation->get('changed_at')->isEmpty()) {
      return (int) $translation->get('changed_at')->value;
    }
    return $translation instanceof NodeInterface ? (int) $translation->getChangedTime() : 0;
  }

  /**
   * Splits text into words.
   *
   * @param string $text
   *   The text.
   *
   * @return string[]
   *   The words.
   */
  private function splitWords(string $text): array {
    return preg_split('/\s+/u', html_entity_decode($text), flags: PREG_SPLIT_NO_EMPTY) ?: [];
  }

  /**
   * Gets the key of a translation's baseline text.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $translation
   *   The translation.
   *
   * @return string
   *   The key.
   */
  private function getBaselineKey(ContentEntityInterface $translation): string {
    return $translation->getEntityTypeId() . ':' . $translation->id() . ':' . $translation->language()->getId();
  }

  /**
   * Gets the store of baseline texts.
   *
   * @return \Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface
   *   The store.
   */
  private function getBaselineStore(): KeyValueStoreExpirableInterface {
    return $this->keyValueExpirableFactory->get('helfi_ai.tone_check_baseline');
  }

}
