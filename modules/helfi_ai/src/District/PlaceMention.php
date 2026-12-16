<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

/**
 * A place mentioned in content, as extracted by the place-mentions service.
 */
final readonly class PlaceMention {

  /**
   * Constructs a new instance.
   *
   * @param string $text
   *   The mention as written in the content.
   * @param string $baseForm
   *   The Finnish base form without a house number, or the number itself for
   *   number types.
   * @param \Drupal\helfi_ai\District\MentionType $type
   *   The kind of mention.
   * @param string|null $number
   *   The house number for addresses ('1 A', '11-13'), the number for number
   *   types, or NULL.
   * @param \Drupal\helfi_ai\District\MentionRole $role
   *   Whether the content is about the place.
   */
  public function __construct(
    public string $text,
    public string $baseForm,
    public MentionType $type,
    public ?string $number,
    public MentionRole $role,
  ) {
  }

  /**
   * Creates a mention from a place-mentions response item.
   *
   * @param array<mixed> $data
   *   The response item.
   *
   * @return self
   *   The mention.
   *
   * @throws \InvalidArgumentException
   *   When the item is not a valid mention.
   */
  public static function fromArray(array $data): self {
    $text = $data['text'] ?? NULL;
    $baseForm = $data['base_form'] ?? NULL;
    $number = $data['number'] ?? NULL;
    $type = is_string($data['type'] ?? NULL) ? MentionType::tryFrom($data['type']) : NULL;
    $role = is_string($data['role'] ?? NULL) ? MentionRole::tryFrom($data['role']) : NULL;

    if (!is_string($text) || !is_string($baseForm) || !$type || !$role || ($number !== NULL && !is_string($number))) {
      throw new \InvalidArgumentException('Invalid place mention');
    }
    return new self($text, $baseForm, $type, $number, $role);
  }

}
