<?php

declare(strict_types=1);

namespace Drupal\helfi_ai\TextServices;

/**
 * Returns fixture responses instead of calling Helfi Text Services.
 */
final class FixtureTextServicesClient implements TextServicesClientInterface {

  /**
   * Summary items.
   */
  private const array SUMMARY = [
    'Tämä on tekoälytiivistelmän ensimmäinen kohta.',
    'Toinen kohta kertoo sivun tärkeimmän asian.',
    'Kolmas kohta kertoo, mitä lukijan kannattaa tehdä seuraavaksi.',
  ];

  /**
   * SEO title suggestions.
   */
  private const array TITLES = [
    'Ensimmäinen otsikkoehdotus',
    'Toinen otsikkoehdotus',
    'Kolmas otsikkoehdotus',
  ];

  /**
   * Delay between streamed parts in microseconds.
   */
  private const int DELAY = 300000;

  /**
   * {@inheritdoc}
   */
  public function send(TextServicesRequest $request): TextServicesResponse {
    return match ($request->service) {
      Service::Summarize => new TextServicesResponse(NULL, ['items' => self::SUMMARY]),
      Service::SeoTitles => new TextServicesResponse(NULL, ['titles' => self::TITLES]),
      Service::Tone => new TextServicesResponse($request->text),
    };
  }

  /**
   * {@inheritdoc}
   */
  public function stream(TextServicesRequest $request): \Generator {
    $response = $this->send($request);
    $text = $response->text ?? json_encode($response->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

    yield ['event' => 'start', 'data' => []];

    // Stream the response in parts.
    foreach (mb_str_split($text, 20) as $part) {
      usleep(self::DELAY);
      yield ['event' => 'delta', 'data' => ['text' => $part]];
    }

    yield [
      'event' => 'done',
      'data' => ['text' => $response->text, 'data' => $response->data],
    ];
  }

}
