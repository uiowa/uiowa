<?php

namespace SiteNow\Cloudflare;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;

/**
 * Reads and writes the Cloudflare zones and DNS records SiteNow sites use.
 */
class CloudflareApi {

  /**
   * The HTTP client, authenticated against the Cloudflare API.
   */
  private Client $http;

  /**
   * Every zone the token can see, keyed by name. Loaded once.
   *
   * @var array|null
   */
  private ?array $zones = NULL;

  /**
   * Constructs the client wrapper.
   *
   * @param string $token
   *   A Cloudflare API token.
   */
  public function __construct(string $token) {
    $this->http = new Client([
      'base_uri' => 'https://api.cloudflare.com/client/v4/',
      'headers' => ['Authorization' => "Bearer {$token}"],
      'timeout' => 30,
    ]);
  }

  /**
   * The zone a host belongs to: the longest zone name the host ends with.
   *
   * @param string $host
   *   A hostname, e.g. "foo.sites.uiowa.edu".
   *
   * @return array|null
   *   The zone, or NULL when no zone the token can see contains the host.
   */
  public function zoneFor(string $host): ?array {
    $this->zones ??= array_column($this->getAll('zones'), NULL, 'name');

    $matches = array_filter(
      array_keys($this->zones),
      fn($zone) => $host === $zone || str_ends_with($host, ".{$zone}")
    );
    if (!$matches) {
      return NULL;
    }

    usort($matches, fn($a, $b) => strlen($b) <=> strlen($a));
    return $this->zones[$matches[0]];
  }

  /**
   * The DNS records in a zone.
   *
   * @param string $zoneId
   *   The zone ID.
   * @param string|null $name
   *   A record name, e.g. "foo.sites.uiowa.edu", or NULL for every record.
   *
   * @return array
   *   The matching records, of any type.
   */
  public function records(string $zoneId, ?string $name = NULL): array {
    return $this->getAll("zones/{$zoneId}/dns_records", ($name ? ['name' => $name] : []) + ['per_page' => 5000]);
  }

  /**
   * Turn on proxying for a DNS record.
   *
   * @param string $zoneId
   *   The zone ID.
   * @param string $recordId
   *   The record ID.
   */
  public function proxy(string $zoneId, string $recordId): void {
    $this->request('PATCH', "zones/{$zoneId}/dns_records/{$recordId}", ['json' => ['proxied' => TRUE]]);
  }

  /**
   * The status of the edge certificate covering each of several hosts.
   *
   * @param string $zoneId
   *   The zone ID.
   * @param string[] $hosts
   *   The hostnames.
   *
   * @return array
   *   Each host's certificate pack status, e.g. "active" or
   *   "pending_validation", or NULL when no pack covers it, keyed by host.
   *   "active" when any pack covering the host is active.
   */
  public function certificateStatuses(string $zoneId, array $hosts): array {
    $packs = $this->getAll("zones/{$zoneId}/ssl/certificate_packs", ['status' => 'all']);
    $statuses = [];

    foreach ($hosts as $host) {
      $statuses[$host] = NULL;
      foreach ($packs as $pack) {
        if (in_array($host, $pack['hosts'] ?? [], TRUE)) {
          $statuses[$host] = $pack['status'];
          if ($pack['status'] === 'active') {
            break;
          }
        }
      }
    }

    return $statuses;
  }

  /**
   * Find a list in an account by name.
   *
   * @param string $accountId
   *   The account ID.
   * @param string $name
   *   The list name.
   *
   * @return array|null
   *   The list, or NULL when there is none with that name.
   */
  public function findList(string $accountId, string $name): ?array {
    foreach ($this->request('GET', "accounts/{$accountId}/rules/lists")['result'] as $list) {
      if ($list['name'] === $name) {
        return $list;
      }
    }
    return NULL;
  }

  /**
   * The hostnames in a hostname list.
   *
   * @param string $accountId
   *   The account ID.
   * @param string $listId
   *   The list ID.
   *
   * @return string[]
   *   The hostnames.
   */
  public function listHostnames(string $accountId, string $listId): array {
    $hosts = [];
    $cursor = NULL;

    do {
      $response = $this->request('GET', "accounts/{$accountId}/rules/lists/{$listId}/items", [
        'query' => array_filter(['per_page' => 500, 'cursor' => $cursor]),
      ]);
      foreach ($response['result'] as $item) {
        $hosts[] = $item['hostname']['url_hostname'];
      }
      $cursor = $response['result_info']['cursors']['after'] ?? NULL;
    } while ($cursor && $response['result']);

    return $hosts;
  }

  /**
   * Replace every hostname in a hostname list, and wait for it to finish.
   *
   * @param string $accountId
   *   The account ID.
   * @param string $listId
   *   The list ID.
   * @param string[] $hosts
   *   The hostnames the list should hold.
   *
   * @throws \RuntimeException
   *   If the replacement fails or does not finish in time.
   */
  public function replaceHostnames(string $accountId, string $listId, array $hosts): void {
    $items = array_map(fn($host) => ['hostname' => ['url_hostname' => $host]], array_values($hosts));
    $operation = $this->request('PUT', "accounts/{$accountId}/rules/lists/{$listId}/items", ['json' => $items])['result']['operation_id'];

    for ($attempt = 0; $attempt < 60; $attempt++) {
      $result = $this->request('GET', "accounts/{$accountId}/rules/lists/bulk_operations/{$operation}")['result'];
      if ($result['status'] === 'completed') {
        return;
      }
      if ($result['status'] === 'failed') {
        throw new \RuntimeException('Cloudflare could not update the list: ' . ($result['error'] ?? 'no reason given'));
      }
      sleep(2);
    }

    throw new \RuntimeException('Cloudflare did not finish updating the list within two minutes. Check it in the dashboard before running again.');
  }

  /**
   * Fetch every page of a list endpoint.
   *
   * @param string $path
   *   The endpoint, relative to the API root.
   * @param array $query
   *   Query parameters.
   *
   * @return array
   *   The results from all pages.
   */
  private function getAll(string $path, array $query = []): array {
    $results = [];
    $page = 1;

    do {
      $response = $this->request('GET', $path, ['query' => $query + ['per_page' => 50, 'page' => $page]]);
      $results = array_merge($results, $response['result']);
      $pages = $response['result_info']['total_pages'] ?? 1;
    } while ($page++ < $pages);

    return $results;
  }

  /**
   * Send a request and decode the response.
   *
   * @param string $method
   *   The HTTP method.
   * @param string $path
   *   The endpoint, relative to the API root.
   * @param array $options
   *   Guzzle request options.
   *
   * @return array
   *   The decoded response body.
   *
   * @throws \RuntimeException
   *   If the request fails or Cloudflare reports an error.
   */
  private function request(string $method, string $path, array $options = []): array {
    try {
      $body = (string) $this->http->request($method, $path, $options)->getBody();
    }
    catch (RequestException $e) {
      $body = $e->hasResponse() ? (string) $e->getResponse()->getBody() : '';
      $errors = json_decode($body, TRUE)['errors'] ?? [];
      $message = $errors ? implode('; ', array_column($errors, 'message')) : $e->getMessage();
      throw new \RuntimeException("Cloudflare {$method} {$path} failed: {$message}", 0, $e);
    }
    catch (GuzzleException $e) {
      throw new \RuntimeException("Cloudflare {$method} {$path} failed: {$e->getMessage()}", 0, $e);
    }

    return json_decode($body, TRUE);
  }

}
