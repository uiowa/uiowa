<?php

namespace Drupal\uiowa_core;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * A base class for API client services.
 */
abstract class ApiClientBase implements ApiClientInterface {

  use StringTranslationTrait;

  /**
   * The length of time the cache.
   */
  protected int $cacheLength = 60;

  /**
   * Constructs a DispatchApiClient object.
   *
   * @param \GuzzleHttp\ClientInterface $client
   *   The HTTP client.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache
   *   The cache backend.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The Config Factory object.
   */
  public function __construct(protected ClientInterface $client, protected LoggerInterface $logger, protected CacheBackendInterface $cache, protected ConfigFactoryInterface $configFactory) {}

  /**
   * The last response object that was returned with the API.
   */
  protected ?ResponseInterface $lastResponse = NULL;

  /**
   * {@inheritdoc}
   */
  abstract public function basePath(): string;

  /**
   * Returns a string for constructing cache ID's.
   *
   * @return string
   *   The base cache ID string.
   */
  abstract protected function getCacheIdBase();

  /**
   * Get a cache ID for a request.
   *
   * @param string $endpoint
   *   The endpoint.
   * @param array $options
   *   The options.
   *
   * @return string
   *   The cache ID.
   */
  protected function getRequestCacheId(string $endpoint, array $options) {
    // Create a hash for the CID. Can always be decoded for debugging purposes.
    $hash = base64_encode($endpoint . serialize($options));

    return "{$this->getCacheIdBase()}:request:$hash";
  }

  /**
   * {@inheritdoc}
   */
  public function lastResponse(): ?ResponseInterface {
    return $this->lastResponse;
  }

  /**
   * {@inheritdoc}
   */
  public function request(string $method, string $endpoint, array $options = [], $application = 'json') {
    // Clear the previous response so a failed request cannot leave a stale
    // response behind for callers of lastResponse().
    $this->lastResponse = NULL;

    // Encode any special characters and trim duplicate slash.
    if (!str_starts_with($endpoint, $this->basePath())) {
      $endpoint = UrlHelper::encodePath(ltrim($endpoint, '/'));
      $endpoint = $this->basePath() . $endpoint;
    }

    $this->addAuthToOptions($options);

    // Re-set Accept header in case it was accidentally left out of $options.
    $application = (!in_array($application, ['json', 'xml'])) ? 'json' : $application;
    $options['headers']['Accept'] = "application/{$application}";

    try {
      $this->lastResponse = $this->client->request($method, $endpoint, $options);
    }
    catch (ConnectException $e) {
      $this->logger->error('Unable to connect to the endpoint @endpoint: @code @error', [
        '@endpoint' => $endpoint,
        '@code' => $e->getCode(),
        '@error' => $e->getMessage(),
      ]);

      return FALSE;
    }
    catch (RequestException $e) {
      $this->logRequestException($endpoint, $e);

      return FALSE;
    }
    catch (GuzzleException $e) {
      $this->logger->error('Unable to connect to the endpoint @endpoint: @code @error', [
        '@endpoint' => $endpoint,
        '@code' => $e->getCode(),
        '@error' => $e->getMessage(),
      ]);

      return FALSE;
    }

    try {
      $body = (string) $this->lastResponse->getBody()->getContents();
    }
    catch (\Throwable $e) {
      $this->logger->error('Unable to read the response body from @endpoint: @error', [
        '@endpoint' => $endpoint,
        '@error' => $e->getMessage(),
      ]);

      return FALSE;
    }

    switch ($application) {
      case 'json':
        if ($body === '') {
          // A successful request may return an empty body (for example a
          // 201/204 response without content). Treat it as no data rather
          // than a JSON parse failure, so callers do not mistake it for a
          // failed request.
          $data = [];
        }
        else {
          $data = json_decode($body);
          if (json_last_error() !== JSON_ERROR_NONE) {
            $this->logger->error('Unable to parse the JSON response from @endpoint: @error', [
              '@endpoint' => $endpoint,
              '@error' => json_last_error_msg(),
            ]);

            return FALSE;
          }
        }
        break;

      case 'xml':
        if ($body === '') {
          // Mirror the JSON branch: an empty body carries no data rather
          // than being a parse failure.
          $data = [];
          break;
        }
        // Quick and dirty way to use the XML and JSON parsers
        // to convert from XML to an associative PHP array. XML
        // allows non-unique names in children unlike JSON, so
        // we encode to force unique names, then decode to
        // convert to an array. Based on
        // https://hakre.wordpress.com/2013/07/09/simplexml-and-json-encode-in-php-part-i/
        $xml = simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR);
        if ($xml === FALSE) {
          $this->logger->error('Unable to parse the XML response from @endpoint.', [
            '@endpoint' => $endpoint,
          ]);

          return FALSE;
        }
        $data = json_decode(
          json_encode($xml),
          TRUE
        );
        // Place the contents back into the XML parent's namespace.
        $data = [$xml->getName() => $data];
        break;

      default:
        $data = [];

    }

    $this->logger->info('API request sent to: <em>@endpoint</em> and returned code: <em>@code</em>', [
      '@endpoint' => $endpoint,
      '@code' => $this->lastResponse->getStatusCode(),
    ]);

    return $data;
  }

  /**
   * Logs a request exception that may not have a response attached.
   *
   * @param string $endpoint
   *   The endpoint requested.
   * @param \GuzzleHttp\Exception\RequestException $e
   *   The request exception.
   */
  protected function logRequestException(string $endpoint, RequestException $e): void {
    $this->logger->error('Error encountered getting data from @endpoint: @code @error', [
      '@endpoint' => $endpoint,
      '@code' => $e->getCode(),
      '@error' => $this->exceptionDetail($e),
    ]);
  }

  /**
   * Returns the response body of an exception, or its message if absent.
   *
   * A cURL-level failure (for example an incomplete response) can throw a
   * RequestException with no response object attached.
   *
   * @param \GuzzleHttp\Exception\RequestException $e
   *   The request exception.
   *
   * @return string
   *   The error detail.
   */
  protected function exceptionDetail(RequestException $e): string {
    $response = $e->getResponse();
    if ($response === NULL) {
      return $e->getMessage();
    }
    try {
      $body = (string) $response->getBody()->getContents();
    }
    catch (\Throwable) {
      return $e->getMessage();
    }
    return $body !== '' ? $body : $e->getMessage();
  }

  /**
   * {@inheritdoc}
   */
  public function get($endpoint, array $options = [], $type = 'json') {
    return $this->methodlessRequest($endpoint, $options, $type, 'GET');
  }

  /**
   * {@inheritdoc}
   */
  public function post($endpoint, array $options = [], $type = 'json') {
    return $this->methodlessRequest($endpoint, $options, $type, 'POST');
  }

  /**
   * Performs either a 'GET' or 'POST' request and returns response data.
   *
   * @param string $endpoint
   *   The endpoint.
   * @param array $options
   *   The options.
   * @param string $type
   *   The application to accept, e.g. json or xml.
   * @param string $method
   *   The request method, either 'GET' or 'POST'.
   *
   * @return false|mixed
   *   The response data or FALSE.
   */
  public function methodlessRequest(string $endpoint, array $options = [], string $type = 'json', string $method = 'GET'): mixed {
    $cache_id = $this->getRequestCacheId($endpoint, $options);
    // Allow per-request cache override via options.
    $cache_length = NULL;
    if (isset($options['cache_length'])) {
      $cache_length = (int) $options['cache_length'];
      unset($options['cache_length']);
    }

    if ($cache = $this->cache->get($cache_id)) {
      $data = $cache->data;
    }
    else {
      $data = $this->request($method, $endpoint, $options, $type);
      if ($data) {
        // Cache for time specified by cacheLength or through get() options.
        $expire = time() + ($cache_length ?? $this->cacheLength);
        $this->cache->set($cache_id, $data, $expire);
      }
    }

    return $data;
  }

  /**
   * {@inheritdoc}
   */
  public function getClient(): ClientInterface {
    return $this->client;
  }

  /**
   * {@inheritdoc}
   */
  public function addAuthToOptions(array &$options = []): void {}

}
