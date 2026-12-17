<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\District;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\helfi_ai\Service\TextServicesGenerator;
use Drupal\helfi_ai\TextServices\Service;
use Drupal\helfi_ai\TextServices\TextServicesClientInterface;
use Drupal\helfi_ai\TextServices\TextServicesException;
use Drupal\helfi_ai\TextServices\TextServicesRequest;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Guesses which Helsinki districts (kaupunginosat) a text concerns.
 *
 * 1. Text Services place-relevance (a Decision service) gives the probability
 *    that the text concerns a specific place. Below the threshold the guess
 *    is empty and no more calls are made.
 * 2. Text Services place-mentions extracts the places mentioned.
 * 3. DistrictResolver resolves them from the city's open registers. The
 *    language model never decides a district.
 *
 * The caller prepares the text: confidential or hidden content must not be
 * sent, and instance-specific parts (such as a decision's appeal
 * instructions) are removed before the call. Nothing is stored.
 */
class DistrictGuesser {

  /**
   * The version of the services and rules. Change it when they change.
   */
  public const string VERSION = 'place-relevance@1;place-mentions@1;resolver@1';

  /**
   * The default minimum place-relevance probability.
   */
  public const float DEFAULT_THRESHOLD = 0.4;

  /**
   * Description of the house number in the place-mentions schema.
   */
  private const string NUMBER_DESCRIPTION = "House number in register format ('1 A', '11-13') for addresses; "
    . 'the number for number types; otherwise null.';

  /**
   * JSON schema of the place-mentions response.
   *
   * The descriptions guide the model, so keep them in step with the service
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
            'type' => [
              'type' => 'string',
              'enum' => [
                'address',
                'street',
                'district_name',
                'district_number',
                'block',
                'property_id',
                'plan_number',
                'named_place',
              ],
            ],
            'number' => [
              'type' => ['string', 'null'],
              'description' => self::NUMBER_DESCRIPTION,
            ],
            'role' => [
              'type' => 'string',
              'enum' => ['subject', 'incidental'],
            ],
          ],
        ],
      ],
    ],
  ];

  public function __construct(
    private readonly TextServicesClientInterface $client,
    private readonly DistrictResolver $resolver,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly TimeInterface $time,
    #[Autowire(service: 'logger.channel.helfi_ai')] private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * Guesses the districts a text concerns.
   *
   * Takes 0.3–3 seconds for a text that is not about a specific place, and
   * typically 5–30 seconds otherwise, so call it in the background.
   *
   * @param string $text
   *   The prepared plain text. It is trimmed and cut to
   *   TextServicesGenerator::MAX_CONTENT_LENGTH characters.
   * @param string $langcode
   *   The language of the text.
   *
   * @return \Drupal\helfi_ai\District\DistrictGuess
   *   The guess.
   *
   * @throws \Drupal\helfi_ai\TextServices\TextServicesException
   *   When a Text Services call fails or returns an invalid response.
   * @throws \Drupal\helfi_ai\District\WfsException
   *   When a register cannot be read.
   */
  public function guess(string $text, string $langcode): DistrictGuess {
    $text = mb_substr(trim($text), 0, TextServicesGenerator::MAX_CONTENT_LENGTH);

    if ($text === '') {
      return $this->createGuess([], NULL, []);
    }

    $response = $this->client->send(new TextServicesRequest(Service::PlaceRelevance, $text, $langcode));
    $relevance = $response->data['place']['noul'] ?? NULL;

    if (!is_int($relevance) && !is_float($relevance)) {
      throw new TextServicesException('Invalid place-relevance response');
    }
    $relevance = (float) $relevance;

    if ($relevance < $this->threshold()) {
      $this->log($relevance, 0, []);
      return $this->createGuess([], $relevance, []);
    }

    $response = $this->client->send(new TextServicesRequest(Service::PlaceMentions, $text, $langcode, self::MENTIONS_SCHEMA));
    $mentions = $this->parseMentions($response->data);
    $resolved = $this->resolver->resolve($mentions);
    $this->log($relevance, count($mentions), $resolved->districts);

    return $this->createGuess($resolved->districts, $relevance, $resolved->evidence);
  }

  /**
   * Gets the minimum place-relevance probability.
   *
   * @return float
   *   The threshold.
   */
  public function threshold(): float {
    $value = $this->configFactory->get('helfi_ai.settings')->get('district_guess.threshold');

    return is_numeric($value) ? (float) $value : self::DEFAULT_THRESHOLD;
  }

  /**
   * Parses the place-mentions response.
   *
   * @param array<mixed>|null $data
   *   The response data.
   *
   * @return list<\Drupal\helfi_ai\District\PlaceMention>
   *   The valid mentions.
   *
   * @throws \Drupal\helfi_ai\TextServices\TextServicesException
   *   When the response has no mention list.
   */
  private function parseMentions(?array $data): array {
    if (!is_array($data['mentions'] ?? NULL)) {
      throw new TextServicesException('Invalid place-mentions response');
    }

    $mentions = [];
    foreach ($data['mentions'] as $item) {
      try {
        $mentions[] = PlaceMention::fromArray(is_array($item) ? $item : []);
      }
      catch (\InvalidArgumentException) {
        $this->logger->warning('Skipped an invalid place mention.');
      }
    }
    return $mentions;
  }

  /**
   * Creates a guess.
   *
   * @param list<int> $numbers
   *   The district numbers.
   * @param float|null $relevance
   *   The place relevance.
   * @param list<\Drupal\helfi_ai\District\Evidence> $evidence
   *   The evidence.
   *
   * @return \Drupal\helfi_ai\District\DistrictGuess
   *   The guess.
   */
  private function createGuess(array $numbers, ?float $relevance, array $evidence): DistrictGuess {
    return new DistrictGuess(
      array_map(Districts::get(...), $numbers),
      $relevance,
      $evidence,
      new \DateTimeImmutable('@' . $this->time->getCurrentTime()),
      self::VERSION,
    );
  }

  /**
   * Logs a guess without its text or mentions.
   *
   * @param float $relevance
   *   The place relevance.
   * @param int $mentionCount
   *   The number of mentions extracted.
   * @param list<int> $districts
   *   The district numbers.
   */
  private function log(float $relevance, int $mentionCount, array $districts): void {
    $this->logger->info('District guess: relevance @relevance, @mentions mentions, districts [@districts].', [
      '@relevance' => round($relevance, 4),
      '@mentions' => $mentionCount,
      '@districts' => implode(', ', $districts),
    ]);
  }

}
