<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_ai\Unit\TextServices;

use Drupal\helfi_ai\TextServices\Service;
use Drupal\helfi_ai\TextServices\TextServicesClient;
use Drupal\helfi_ai\TextServices\TextServicesException;
use Drupal\helfi_ai\TextServices\TextServicesRequest;
use Drupal\helfi_ai\TextServices\TextServicesResponse;
use Drupal\Tests\helfi_api_base\Traits\ApiTestTrait;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * Tests the Helfi Text Services client.
 */
#[Group('helfi_ai')]
#[CoversClass(TextServicesClient::class)]
#[CoversClass(TextServicesResponse::class)]
#[UsesClass(Service::class)]
#[UsesClass(TextServicesRequest::class)]
class TextServicesClientTest extends UnitTestCase {

  use ApiTestTrait;

  /**
   * Request history.
   *
   * @var array<int, array{request: \Psr\Http\Message\RequestInterface, options: array<string, mixed>}>
   */
  private array $history = [];

  /**
   * Creates a client that returns the given responses.
   *
   * @param array<\Psr\Http\Message\ResponseInterface|\GuzzleHttp\Exception\GuzzleException> $responses
   *   The responses.
   *
   * @return \Drupal\helfi_ai\TextServices\TextServicesClient
   *   The client.
   */
  private function createClient(array $responses): TextServicesClient {
    return new TextServicesClient(
      $this->createMockHistoryMiddlewareHttpClient($this->history, $responses),
      $this->getConfigFactoryStub([
        'helfi_ai.settings' => ['text_services' => ['api_key' => 'test-key']],
      ]),
    );
  }

  /**
   * Reads a fixture file.
   */
  private function fixture(string $name): string {
    return (string) file_get_contents(__DIR__ . '/../../../fixtures/' . $name);
  }

  /**
   * A request is posted to the service with the key and unescaped text.
   */
  public function testSendRequest(): void {
    $client = $this->createClient([new Response(200, [], $this->fixture('tone.json'))]);

    $response = $client->send(new TextServicesRequest(Service::Tone, '<p>Hyvää päivää</p>', 'fi'));

    $this->assertStringStartsWith('<h2>Asukaspysäköinti</h2>', (string) $response->text);
    $this->assertNull($response->data);

    $request = $this->history[0]['request'];
    $this->assertSame('POST', $request->getMethod());
    $this->assertSame(TextServicesClient::BASE_URL . '/v1/tone-of-voice', (string) $request->getUri());
    $this->assertSame('test-key', $request->getHeaderLine('X-API-Key'));
    $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
    // The text is not unicode-escaped.
    $this->assertSame('{"text":"<p>Hyvää päivää</p>","content_language":"fi"}', (string) $request->getBody());
  }

  /**
   * A JSON schema is sent as the response format.
   */
  public function testSendJsonSchema(): void {
    $client = $this->createClient([new Response(200, [], $this->fixture('titles.json'))]);
    $schema = ['type' => 'object'];

    $response = $client->send(new TextServicesRequest(Service::SeoTitles, 'Teksti', 'fi', $schema));

    $this->assertCount(3, $response->data['titles'] ?? []);
    $request = $this->history[0]['request'];
    $this->assertSame(TextServicesClient::BASE_URL . '/v1/seo-title-suggestions', (string) $request->getUri());
    $this->assertSame([
      'text' => 'Teksti',
      'content_language' => 'fi',
      'response_format' => 'json_structure',
      'json_schema' => $schema,
    ], json_decode((string) $request->getBody(), TRUE));
  }

  /**
   * A Decision service gets only the text, without the content language.
   */
  public function testSendDecision(): void {
    $client = $this->createClient([
      new Response(200, [], '{"data": {"probability": 0.85}}'),
    ]);

    $response = $client->send(new TextServicesRequest(Service::PlaceRelevance, 'Kalliossa "puisto"', 'sv'));

    $this->assertSame(['probability' => 0.85], $response->data);
    $request = $this->history[0]['request'];
    $this->assertSame(TextServicesClient::BASE_URL . '/dev/place-relevance', (string) $request->getUri());
    $this->assertSame('{"text":"Kalliossa \"puisto\""}', (string) $request->getBody());
  }

  /**
   * The place-mentions service gets the language and the JSON schema.
   */
  public function testSendPlaceMentions(): void {
    $client = $this->createClient([
      new Response(200, [], '{"data": {"mentions": []}}'),
    ]);
    $schema = ['type' => 'object', 'properties' => ['mentions' => ['type' => 'array']]];

    $response = $client->send(new TextServicesRequest(Service::PlaceMentions, 'Mannerheimintie 1', 'fi', $schema));

    $this->assertSame(['mentions' => []], $response->data);
    $request = $this->history[0]['request'];
    $this->assertSame(TextServicesClient::BASE_URL . '/dev/place-mentions', (string) $request->getUri());
    $this->assertSame([
      'text' => 'Mannerheimintie 1',
      'content_language' => 'fi',
      'response_format' => 'json_structure',
      'json_schema' => $schema,
    ], json_decode((string) $request->getBody(), TRUE));
  }

  /**
   * An error response throws with the HTTP status and the error message.
   */
  #[TestWith([400, '{"error": "Something failed"}', 'Something failed'])]
  #[TestWith([502, '<html>Bad Gateway</html>', 'Bad Gateway'])]
  public function testErrorResponse(int $status, string $body, string $error): void {
    $client = $this->createClient([new Response($status, [], $body)]);

    $this->expectException(TextServicesException::class);
    $this->expectExceptionCode($status);
    $this->expectExceptionMessage("HTTP $status: $error");
    $client->send(new TextServicesRequest(Service::Tone, 'Teksti', 'fi'));
  }

  /**
   * A connection error throws with code 0.
   */
  public function testConnectionError(): void {
    $client = $this->createClient([
      new ConnectException('Connection timed out', new Request('POST', TextServicesClient::BASE_URL)),
    ]);

    $this->expectException(TextServicesException::class);
    $this->expectExceptionCode(0);
    $this->expectExceptionMessage('Connection timed out');
    $client->send(new TextServicesRequest(Service::Tone, 'Teksti', 'fi'));
  }

  /**
   * A response that is not a valid API response throws.
   */
  #[TestWith(['not json', 'Invalid response'])]
  #[TestWith(['{"analysis": null}', 'Invalid response'])]
  public function testInvalidResponse(string $body, string $message): void {
    $client = $this->createClient([new Response(200, [], $body)]);

    $this->expectException(TextServicesException::class);
    $this->expectExceptionMessage($message);
    $client->send(new TextServicesRequest(Service::Tone, 'Teksti', 'fi'));
  }

  /**
   * A streamed response yields the decoded events.
   */
  public function testStream(): void {
    $client = $this->createClient([
      new Response(200, [], $this->fixture('tone-stream.txt')),
    ]);

    $events = iterator_to_array($client->stream(new TextServicesRequest(Service::Tone, 'Teksti', 'fi')), FALSE);

    $this->assertSame(['event' => 'start', 'data' => []], $events[0]);
    $this->assertSame(['event' => 'delta', 'data' => ['text' => '<h']], $events[1]);
    $done = end($events);
    $this->assertSame('done', $done['event']);
    $this->assertStringStartsWith('<h2>Asukaspysäköinti</h2>', $done['data']['text']);

    $this->assertSame(['text' => 'Teksti', 'content_language' => 'fi', 'stream' => TRUE], json_decode((string) $this->history[0]['request']->getBody(), TRUE));
    $this->assertTrue($this->history[0]['options']['stream']);
  }

  /**
   * An event is yielded as soon as it has arrived, before the stream ends.
   */
  public function testStreamYieldsEventsAsTheyArrive(): void {
    $arrived = "event: start\ndata: {}\n\n";
    $offset = 0;
    // A network stream whose read() would wait for data that hasn't arrived.
    $body = FnStream::decorate(Utils::streamFor(''), [
      'read' => function (int $length) use ($arrived, &$offset): string {
        if ($offset + $length > strlen($arrived)) {
          throw new \LogicException('Read would wait for data that has not arrived.');
        }
        $chunk = substr($arrived, $offset, $length);
        $offset += $length;
        return $chunk;
      },
      'eof' => fn (): bool => FALSE,
    ]);
    $client = $this->createClient([new Response(200, [], $body)]);

    $events = $client->stream(new TextServicesRequest(Service::Tone, 'Teksti', 'fi'));

    $this->assertSame(['event' => 'start', 'data' => []], $events->current());
  }

  /**
   * A stream that stalls until the read timeout throws.
   */
  public function testStreamTimesOut(): void {
    $body = FnStream::decorate(Utils::streamFor(''), [
      'read' => fn (): string => '',
      'eof' => fn (): bool => FALSE,
      'getMetadata' => fn (?string $key = NULL): bool => $key === 'timed_out',
    ]);
    $client = $this->createClient([new Response(200, [], $body)]);

    $this->expectException(TextServicesException::class);
    $this->expectExceptionMessage('stream timed out');
    iterator_to_array($client->stream(new TextServicesRequest(Service::Tone, 'Teksti', 'fi')));
  }

  /**
   * A stream that fails or ends before the done event throws.
   */
  #[TestWith(["event: error\ndata: {\"error\": \"Model request failed\"}\n\n", 'Model request failed'])]
  #[TestWith(["event: delta\ndata: {\"text\": \"Hei\"}\n\n", 'ended before the done event'])]
  public function testStreamFails(string $body, string $message): void {
    $client = $this->createClient([new Response(200, [], $body)]);

    $this->expectException(TextServicesException::class);
    $this->expectExceptionMessage($message);
    iterator_to_array($client->stream(new TextServicesRequest(Service::Tone, 'Teksti', 'fi')));
  }

}
