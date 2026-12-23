<?php

namespace Uiowa\Tests\PHPUnit\Unit;

use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use SiteNow\Cloudflare\CloudflareApi;

/**
 * Unit tests for matching hosts to edge certificate packs.
 *
 * Cloudflare is replaced with a canned certificate pack response.
 *
 * @group unit
 */
class CloudflareApiCertificateStatusesTest extends UnitTestCase {

  /**
   * Get the statuses for hosts, given the packs Cloudflare would return.
   *
   * @param array $packs
   *   Certificate packs, each with "hosts" and "status".
   * @param string[] $hosts
   *   The hosts to look up.
   *
   * @return array
   *   Each host's status, or NULL when no pack covers it.
   */
  private function statuses(array $packs, array $hosts): array {
    $body = json_encode(['result' => $packs, 'result_info' => ['total_pages' => 1]]);
    $client = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $body)]))]);

    $api = new CloudflareApi('test-token');
    (new \ReflectionProperty($api, 'http'))->setValue($api, $client);

    return $api->certificateStatuses('zone-id', $hosts);
  }

  /**
   * A pack that lists the host by name still matches.
   */
  public function testExactHostMatches(): void {
    $packs = [['hosts' => ['foo.sites.uiowa.edu'], 'status' => 'active']];

    $this->assertSame(['foo.sites.uiowa.edu' => 'active'], $this->statuses($packs, ['foo.sites.uiowa.edu']));
  }

  /**
   * A wildcard pack covers a host one label below it, as in the medicine zone.
   */
  public function testWildcardCoversOneLabelBelow(): void {
    $packs = [['hosts' => ['medicine.uiowa.edu', '*.medicine.uiowa.edu'], 'status' => 'active']];

    $this->assertSame([
      'foo.medicine.uiowa.edu' => 'active',
      'www.medicine.uiowa.edu' => 'active',
      'medicine.uiowa.edu' => 'active',
    ], $this->statuses($packs, ['foo.medicine.uiowa.edu', 'www.medicine.uiowa.edu', 'medicine.uiowa.edu']));
  }

  /**
   * A wildcard does not cover two levels down, or a different parent.
   */
  public function testWildcardDoesNotOverreach(): void {
    $packs = [['hosts' => ['*.medicine.uiowa.edu'], 'status' => 'active']];

    $this->assertSame([
      'a.b.medicine.uiowa.edu' => NULL,
      'foo.other.uiowa.edu' => NULL,
    ], $this->statuses($packs, ['a.b.medicine.uiowa.edu', 'foo.other.uiowa.edu']));
  }

  /**
   * An active pack wins over a pending one, in either order.
   */
  public function testActivePackWinsOverPending(): void {
    $pending = ['hosts' => ['*.medicine.uiowa.edu'], 'status' => 'pending_validation'];
    $active = ['hosts' => ['*.medicine.uiowa.edu'], 'status' => 'active'];

    $this->assertSame(['foo.medicine.uiowa.edu' => 'active'], $this->statuses([$pending, $active], ['foo.medicine.uiowa.edu']));
    $this->assertSame(['foo.medicine.uiowa.edu' => 'active'], $this->statuses([$active, $pending], ['foo.medicine.uiowa.edu']));
  }

  /**
   * A host no pack covers has no status.
   */
  public function testUncoveredHostIsNull(): void {
    $this->assertSame(['foo.sites.uiowa.edu' => NULL], $this->statuses([], ['foo.sites.uiowa.edu']));
  }

}
