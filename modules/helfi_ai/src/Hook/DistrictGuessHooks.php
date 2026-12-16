<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\Hook;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\DependencyInjection\AutowireTrait;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\helfi_ai\District\DistrictGuessRepository;
use Drupal\helfi_ai\District\DistrictGuessScheduler;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Hook implementations for district guesses.
 */
class DistrictGuessHooks {

  use AutowireTrait;

  public function __construct(
    private readonly DistrictGuessScheduler $scheduler,
    private readonly DistrictGuessRepository $repository,
    private readonly Connection $database,
    #[Autowire(service: 'logger.channel.helfi_ai')]
    private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * Implements hook_entity_field_access().
   *
   * The district is for code and search indexes only. Output such as
   * JSON:API is cached with the node, which the background guess does not
   * invalidate, so it would show an outdated value.
   */
  #[Hook('entity_field_access')]
  public function entityFieldAccess(string $operation, FieldDefinitionInterface $field_definition): AccessResultInterface {
    if ($field_definition->getTargetEntityTypeId() === 'node' && $field_definition->getName() === 'district') {
      return AccessResult::forbidden('The district is not exposed.');
    }
    return AccessResult::neutral();
  }

  /**
   * Implements hook_ENTITY_TYPE_insert() for node entities.
   */
  #[Hook('node_insert')]
  public function nodeInsert(NodeInterface $node): void {
    $this->scheduleTranslations($node, FALSE);
  }

  /**
   * Implements hook_ENTITY_TYPE_update() for node entities.
   */
  #[Hook('node_update')]
  public function nodeUpdate(NodeInterface $node): void {
    $this->scheduleTranslations($node, TRUE);
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for node entities.
   */
  #[Hook('node_delete')]
  public function nodeDelete(NodeInterface $node): void {
    $id = (string) $node->id();
    $this->afterCommit(fn () => $this->repository->deleteEntity('node', $id));
  }

  /**
   * Implements hook_ENTITY_TYPE_translation_delete() for node entities.
   */
  #[Hook('node_translation_delete')]
  public function nodeTranslationDelete(NodeInterface $translation): void {
    $id = (string) $translation->id();
    $langcode = $translation->language()->getId();
    $this->afterCommit(fn () => $this->repository->deleteTranslation('node', $id, $langcode));
  }

  /**
   * Marks the translations of a saved node for guessing.
   *
   * Only marks rows; the guess is made in the background.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The saved node.
   * @param bool $changedOnly
   *   Mark only translations that changed, or have no guess yet.
   */
  private function scheduleTranslations(NodeInterface $node, bool $changedOnly): void {
    // Drafts are skipped: the guess is made from the default revision.
    if (!$node->isDefaultRevision() || !$this->scheduler->hasSubscribers()) {
      return;
    }
    $id = (string) $node->id();
    $langcodes = [];
    foreach (array_keys($node->getTranslationLanguages()) as $langcode) {
      // Whether a translation changed is known only while saving.
      $langcodes[$langcode] = !$changedOnly || $node->getTranslation($langcode)->hasTranslationChanges();
    }

    $this->afterCommit(function () use ($id, $langcodes): void {
      foreach ($langcodes as $langcode => $changed) {
        // An unchanged translation without a row is marked too, e.g. content
        // created before the guess table existed. Content of a bundle that an
        // instance starts guessing later is marked with the backfill command.
        if ($changed || !$this->repository->load('node', $id, (string) $langcode)) {
          $this->repository->markPending('node', $id, (string) $langcode);
        }
      }
    });
  }

  /**
   * Runs a write to the guess table after the entity has been saved.
   *
   * The entity is written in a transaction. Writing the guess table after it
   * commits keeps a failure here, or a lock conflict with the cron claim,
   * from undoing the save; and nothing is written if the save is rolled back.
   *
   * @param callable(): void $callback
   *   The write.
   */
  private function afterCommit(callable $callback): void {
    $run = function () use ($callback): void {
      try {
        $callback();
      }
      catch (\Throwable $e) {
        $this->logger->error('Could not update the district guess table: @message', ['@message' => $e->getMessage()]);
      }
    };

    $transactions = $this->database->transactionManager();
    if (!$transactions->inTransaction()) {
      $run();
      return;
    }
    $transactions->addPostTransactionCallback(function (bool $success) use ($run): void {
      if ($success) {
        $run();
      }
    });
  }

}
