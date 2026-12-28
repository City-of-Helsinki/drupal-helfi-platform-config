<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

use Drupal\helfi_ai\Service\TextServicesGenerator;
use Drupal\helfi_ai\TextServices\Service;
use Drupal\helfi_ai\TextServices\TextServicesClientInterface;
use Drupal\helfi_ai\TextServices\TextServicesException;
use Drupal\helfi_ai\TextServices\TextServicesRequest;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Guesses the Helsinki district a text concerns.
 *
 * The language model only extracts places; DistrictResolver maps them to a
 * district with the city registers.
 */
class DistrictGuesser {

  /**
   * The version of the services and rules; change it to re-guess everything.
   */
  public const string VERSION = 'place-relevance@1;place-mentions@1;resolver@1';

  /**
   * The minimum place-relevance probability.
   */
  public const float THRESHOLD = 0.4;

  /**
   * Description of the mention number for the model.
   */
  private const string NUMBER_DESCRIPTION = "House number in register format ('1 A', '11-13') for addresses; "
    . 'the number for number types; otherwise null.';

  /**
   * The mention types; DistrictResolver handles each.
   */
  public const array TYPES = [
    'address',
    'street',
    'district_name',
    'district_number',
    'block',
    'property_id',
    'plan_number',
    'named_place',
  ];

  /**
   * JSON schema of the place-mentions response.
   *
   * The descriptions guide the model; keep them in step with the service
   * configuration in Text Services.
   */
  public const array MENTIONS_SCHEMA = [
    'type' => 'object',
    'additionalProperties' => FALSE,
    'required' => ['mentions'],
    'properties' => [
      'mentions' => [
        'type' => 'array',
        'items' => [
          'type' => 'object',
          'additionalProperties' => FALSE,
          'required' => ['text', 'base_form', 'type', 'number', 'role'],
          'properties' => [
            'text' => [
              'type' => 'string',
              'description' => 'The mention exactly as written in the content.',
            ],
            'base_form' => [
              'type' => 'string',
              'description' => 'Finnish nominative singular, official spelling, without house number. For number types, the number.',
            ],
            'type' => ['type' => 'string', 'enum' => self::TYPES],
            'number' => [
              'type' => ['string', 'null'],
              'description' => self::NUMBER_DESCRIPTION,
            ],
            // Incidental mentions are e.g. office addresses.
            'role' => ['type' => 'string', 'enum' => ['subject', 'incidental']],
          ],
        ],
      ],
    ],
  ];

  public function __construct(
    private readonly TextServicesClientInterface $client,
    private readonly DistrictResolver $resolver,
    #[Autowire(service: 'logger.channel.helfi_ai')] private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * Guesses the district of a text; takes up to a minute.
   *
   * @param string $text
   *   Plain text.
   * @param string $langcode
   *   The language of the text.
   *
   * @return int|null
   *   The district number, or NULL.
   *
   * @throws \Drupal\helfi_ai\TextServices\TextServicesException
   * @throws \Drupal\helfi_ai\District\WfsException
   */
  public function guess(string $text, string $langcode): ?int {
    $text = mb_substr($text, 0, TextServicesGenerator::MAX_CONTENT_LENGTH);

    $response = $this->client->send(new TextServicesRequest(Service::PlaceRelevance, $text, $langcode));
    $relevance = $response->data['place']['noul'] ?? NULL;
    if (!is_int($relevance) && !is_float($relevance)) {
      throw new TextServicesException('Invalid place-relevance response');
    }

    $mentions = [];
    if ($relevance >= self::THRESHOLD) {
      $response = $this->client->send(new TextServicesRequest(Service::PlaceMentions, $text, $langcode, self::MENTIONS_SCHEMA));
      $mentions = $this->parseMentions($response->data);
    }
    $district = $mentions ? $this->resolver->resolve($mentions) : NULL;

    // No place names or text in the log.
    $this->logger->info('District guess: relevance @relevance, @mentions mentions, district @district.', [
      '@relevance' => round((float) $relevance, 4),
      '@mentions' => count($mentions),
      '@district' => $district ?? 'none',
    ]);
    return $district;
  }

  /**
   * Gets the valid mentions the content is about from a place-mentions result.
   *
   * @param array<mixed>|null $data
   *   The response data.
   *
   * @return list<array{base_form: string, type: string, number: string|null}>
   *   The mentions.
   *
   * @throws \Drupal\helfi_ai\TextServices\TextServicesException
   */
  private function parseMentions(?array $data): array {
    if (!is_array($data['mentions'] ?? NULL)) {
      throw new TextServicesException('Invalid place-mentions response');
    }

    $mentions = [];
    foreach ($data['mentions'] as $item) {
      if (($item['role'] ?? NULL) !== 'subject' || !in_array($item['type'] ?? NULL, self::TYPES, TRUE)) {
        continue;
      }
      $mentions[] = [
        'base_form' => (string) ($item['base_form'] ?? ''),
        'type' => $item['type'],
        'number' => isset($item['number']) ? (string) $item['number'] : NULL,
      ];
    }
    return $mentions;
  }

}
