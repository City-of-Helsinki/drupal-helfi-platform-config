<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_paragraphs_chart\Kernel\Entity;

use Drupal\field\Entity\FieldStorageConfig;
use Drupal\helfi_paragraphs_chart\Entity\Chart;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\media\Entity\Media;

/**
 * Tests the chart paragraph bundle class.
 *
 * @group helfi_paragraphs_chart
 */
class ChartParagraphTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'allowed_formats',
    'breakpoint',
    'content_translation',
    'crop',
    'entity_reference_revisions',
    'field',
    'file',
    'focal_point',
    'diff',
    'helfi_api_base',
    'helfi_media',
    'helfi_media_chart',
    'helfi_paragraphs_chart',
    'image',
    'language',
    'link',
    'linkit',
    'media',
    'media_library',
    'paragraphs',
    'paragraphs_library',
    'responsive_image',
    'system',
    'text',
    'filter',
    'user',
    'views',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->installConfig(['system', 'paragraphs']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('paragraph');
    $this->installEntitySchema('media');
    $this->installEntitySchema('crop');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);

    // Field storage config lives in helfi_base_content module,
    // which would pull a lot of dependencies to the test.
    FieldStorageConfig::create([
      'field_name' => 'field_iframe_title',
      'entity_type' => 'paragraph',
      'type' => 'string',
    ])->save();

    // Then install the rest of your module configs.
    $this->installConfig([
      'focal_point',
      'media_library',
      'helfi_media',
      'helfi_media_chart',
      'helfi_paragraphs_chart',
    ]);
  }

  /**
   * Tests the Chart paragraph bundle behavior.
   */
  public function testChartParagraphFieldsAndIframeTitle(): void {
    // Create a helfi_chart media entity.
    $media = Media::create([
      'bundle' => 'helfi_chart',
      'name' => 'Chart media',
      'status' => 1,
    ]);
    $media->save();

    // Create Chart paragraph with all relevant fields.
    $paragraph = Chart::create([
      'type' => 'chart',
      'field_chart_title' => 'Test title',
      'field_chart_description' => 'Test description',
      'field_iframe_title' => 'Test iframe title',
      'field_chart_chart' => [['target_id' => $media->id()]],
    ]);
    $paragraph->save();

    // Cast to custom Chart class.
    $this->assertInstanceOf(Chart::class, $paragraph);

    // Run the iframe title setter method.
    $paragraph->setMediaEntityIframeTitle();

    // Validate field_chart_title and field_chart_description values.
    $this->assertEquals('Test title', $paragraph->get('field_chart_title')->value);
    $this->assertEquals('Test description', $paragraph->get('field_chart_description')->value);

    // Validate the iframe_title was set on the referenced media entity.
    $referenced = $paragraph->get('field_chart_chart')->referencedEntities();
    $this->assertNotEmpty($referenced);
    $this->assertEquals('Test iframe title', $referenced[0]->iframeTitle ?? NULL);
  }

  /**
   * Tests the iframe title translation.
   */
  public function testSetMediaEntityIframeTitleTranslation(): void {
    $this->installConfig(['language']);
    ConfigurableLanguage::createFromLangcode('fi')->save();
    ConfigurableLanguage::createFromLangcode('sv')->save();

    $media = Media::create([
      'bundle' => 'helfi_chart',
      'name' => 'Chart media',
      'langcode' => 'fi',
      'status' => 1,
    ]);
    $media->addTranslation('sv', ['name' => 'Chart media sv']);
    $media->save();

    $paragraph = Chart::create([
      'type' => 'chart',
      'langcode' => 'sv',
      'field_iframe_title' => 'Swedish iframe title',
      'field_chart_chart' => [['target_id' => $media->id()]],
    ]);
    $paragraph->save();

    $media = $paragraph->get('field_chart_chart')->entity;
    $this->assertInstanceOf(Media::class, $media);
    $translation = $media->getTranslation('sv');
    $paragraph->setMediaEntityIframeTitle();
    $this->assertSame('Swedish iframe title', $translation->iframeTitle ?? NULL);
  }

}
