<?php

namespace Drupal\Tests\uiowa_core\Unit;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\uiowa_core\ApiClientBase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Psr\Log\LoggerInterface;

/**
 * Tests the graceful fallback behavior of ApiClientBase.
 *
 * @group uiowa_core
 * @coversDefaultClass \Drupal\uiowa_core\ApiClientBase
 */
class ApiClientBaseTest extends UnitTestCase {

  /**
   * The mocked logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected LoggerInterface $logger;

  /**
   * The mocked cache backend.
   *
   * @var \Drupal\Core\Cache\CacheBackendInterface
   */
  protected CacheBackendInterface $cache;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->logger = $this->createMock(LoggerInterface::class);
    $this->cache = $this->createMock(CacheBackendInterface::class);
    $this->cache->method('get')->willReturn(FALSE);
  }

  /**
   * Builds an API client whose HTTP handler returns the queued responses.
   *
   * @param array $queue
   *   The responses or exceptions the mock handler will return in order.
   *
   * @return \Drupal\uiowa_core\ApiClientBase
   *   The client under test.
   */
  protected function getApiClient(array $queue): ApiClientBase {
    $client = new Client(['handler' => HandlerStack::create(new MockHandler($queue))]);

    return new class($client, $this->logger, $this->cache, $this->createMock(ConfigFactoryInterface::class)) extends ApiClientBase {

      /**
       * {@inheritdoc}
       */
      public function basePath(): string {
        return 'https://example.com/api/';
      }

      /**
       * {@inheritdoc}
       */
      protected function getCacheIdBase() {
        return 'test_api_client';
      }

    };
  }

  /**
   * A transport failure with no response returns FALSE instead of throwing.
   *
   * An incomplete upstream response surfaces as a cURL-level
   * RequestException with a NULL response, which previously threw an Error
   * from the logger call.
   *
   * @covers ::request
   */
  public function testRequestExceptionWithoutResponse(): void {
    $client = $this->getApiClient([
      new RequestException('cURL error 18: Transfer closed with 3 bytes remaining to read', new Request('GET', 'https://example.com/api/events')),
    ]);
    $this->logger->expects($this->once())
      ->method('error')
      ->with(
        $this->stringContains('@endpoint'),
        $this->callback(static fn(array $context): bool => str_contains($context['@error'], 'cURL error 18'))
      );

    $this->assertFalse($client->request('GET', 'events'));
    $this->assertNull($client->lastResponse());
  }

  /**
   * A successful response with an empty body returns [] rather than FALSE.
   *
   * Callers treat FALSE as a failed request (for example ThankYouForm reads
   * `=== FALSE` as a failed submission), so an empty 2xx body must not be
   * reported as a JSON parse failure.
   *
   * @covers ::request
   */
  public function testEmptyJsonBody(): void {
    $client = $this->getApiClient([
      new Response(200, [], ''),
    ]);

    $this->assertSame([], $client->request('GET', 'events'));
  }

  /**
   * A malformed JSON body returns FALSE and logs one error.
   *
   * @covers ::request
   */
  public function testInvalidJsonBody(): void {
    $client = $this->getApiClient([
      new Response(200, [], '{not json'),
    ]);
    $this->logger->expects($this->once())
      ->method('error')
      ->with($this->stringContains('@endpoint'));

    $this->assertFalse($client->request('GET', 'events'));
  }

  /**
   * A malformed XML body returns FALSE and logs one error.
   *
   * @covers ::request
   */
  public function testInvalidXmlBody(): void {
    $client = $this->getApiClient([
      new Response(200, [], '<not-xml'),
    ]);
    $this->logger->expects($this->once())
      ->method('error')
      ->with($this->stringContains('@endpoint'));

    $this->assertFalse($client->request('GET', 'events', [], 'xml'));
  }

  /**
   * A successful response with an empty XML body returns [] rather than FALSE.
   *
   * The JSON branch already treats an empty body as no data; the XML branch
   * must behave the same way so callers do not read an empty response as a
   * failed request.
   *
   * @covers ::request
   */
  public function testEmptyXmlBody(): void {
    $client = $this->getApiClient([
      new Response(200, [], ''),
    ]);
    $this->logger->expects($this->never())
      ->method('error');

    $this->assertSame([], $client->request('GET', 'events', [], 'xml'));
  }

}
