<?php

declare(strict_types=1);

namespace Drupal\helfi_search\SimilarContent;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeBundleInfoInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Utility\Error;
use Drupal\helfi_api_base\Environment\EnvironmentResolverException;
use Drupal\helfi_api_base\Environment\EnvironmentResolverInterface;
use Elastic\Elasticsearch\Exception\ElasticsearchException;
use Elastic\Transport\Exception\TransportException;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shows an entity next to similar content.
 */
final class SimilarContentController extends ControllerBase {

  /**
   * Static cache so title() and view() share one query.
   *
   * @phpstan-var array<string, \Drupal\helfi_search\SimilarContent\SimilarDocument[]>
   */
  private array $documents = [];

  public function __construct(
    private readonly SimilarContentFinderInterface $finder,
    private readonly EnvironmentResolverInterface $environmentResolver,
    private readonly DateFormatterInterface $dateFormatter,
    private readonly EntityTypeBundleInfoInterface $bundleInfo,
    #[Autowire(service: 'logger.channel.helfi_search')]
    private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * Builds the side-by-side view.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param string $langcode
   *   The translation to show.
   *
   * @return array<string, mixed>
   *   The render array.
   */
  public function view(EntityInterface $entity, string $langcode): array {
    if (!$entity instanceof ContentEntityInterface || !$entity->hasTranslation($langcode)) {
      throw new NotFoundHttpException();
    }

    $translation = $entity->getTranslation($langcode);
    $page = SimilarDocument::fromEntity($translation, $this->activeInstance(), $this->finder->getMarkdown($translation) ?? '');

    $documents = [];
    foreach ($this->documents($translation) as $document) {
      $documents[] = $this->item($document);
    }

    return [
      '#theme' => 'helfi_search_similar_content',
      '#page' => $this->item($page),
      '#documents' => $documents,
      '#edit_url' => $translation->hasLinkTemplate('edit-form') ? $translation->toUrl('edit-form') : NULL,
      '#attached' => ['library' => ['helfi_search/similar_content']],
      '#cache' => [
        'max-age' => 0,
        'tags' => $translation->getCacheTags(),
        'contexts' => ['url', 'user.permissions'],
      ],
    ];
  }

  /**
   * Builds the page title.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param string $langcode
   *   The translation to show.
   */
  public function title(EntityInterface $entity, string $langcode): TranslatableMarkup {
    if (!$entity instanceof ContentEntityInterface || !$entity->hasTranslation($langcode)) {
      throw new NotFoundHttpException();
    }

    $translation = $entity->getTranslation($langcode);

    return $this->formatPlural(
      count($this->documents($translation)),
      'Similar content (1 result)',
      'Similar content (@count results)',
      options: ['context' => 'Helfi search'],
    );
  }

  /**
   * Finds the similar documents once per translation.
   *
   * @return \Drupal\helfi_search\SimilarContent\SimilarDocument[]
   *   The similar documents.
   */
  private function documents(ContentEntityInterface $translation): array {
    $key = $translation->getEntityTypeId() . ':' . $translation->id() . ':' . $translation->language()->getId();

    if (!isset($this->documents[$key])) {
      try {
        $this->documents[$key] = $this->finder->findSimilar($translation);
      }
      catch (ElasticsearchException | TransportException $e) {
        Error::logException($this->logger, $e);
        $this->documents[$key] = [];
      }
    }

    return $this->documents[$key];
  }

  /**
   * Builds the template variables of a document.
   *
   * @param \Drupal\helfi_search\SimilarContent\SimilarDocument $document
   *   The document.
   *
   * @return array<string, mixed>
   *   The document label, url, content, metadata and matching snippets.
   */
  private function item(SimilarDocument $document): array {
    return [
      'label' => $document->label,
      'url' => $document->url,
      'content' => ['#markup' => MarkdownRenderer::render($document->markdown)],
      'instance' => $this->instanceLabel($document->instance),
      'type' => $this->bundleLabel($document->entityType, $document->bundle),
      'published' => $document->published ? $this->dateFormatter->format($document->published, 'custom', 'j.n.Y') : NULL,
      'changed' => $document->changed ? $this->dateFormatter->format($document->changed, 'custom', 'j.n.Y') : NULL,
      'matches' => $document->matches,
    ];
  }

  /**
   * Gets the instance name of this site.
   */
  private function activeInstance(): string {
    try {
      return $this->environmentResolver->getActiveProject()->getName();
    }
    catch (EnvironmentResolverException) {
      return '';
    }
  }

  /**
   * Gets the label of an instance.
   */
  private function instanceLabel(string $instance): string {
    if ($instance === '') {
      return '';
    }

    try {
      return (string) $this->environmentResolver->getProject($instance)->label();
    }
    catch (EnvironmentResolverException) {
      return $instance;
    }
  }

  /**
   * Gets the label of a content type.
   */
  private function bundleLabel(string $entityType, string $bundle): string {
    $label = match ($entityType) {
      'tpr_service' => $this->t('Service', [], ['context' => 'Helfi search']),
      'tpr_unit' => $this->t('Unit', [], ['context' => 'Helfi search']),
      default => $this->bundleInfo->getBundleInfo($entityType)[$bundle]['label'] ?? $bundle,
    };

    return (string) $label;
  }

}
