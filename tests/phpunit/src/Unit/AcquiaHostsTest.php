<?php

namespace Uiowa\Tests\PHPUnit\Unit;

use Drupal\Tests\UnitTestCase;
use SiteNow\Cloudflare\AcquiaHosts;

/**
 * Unit tests for finding hostnames in DNS that lead to Acquia.
 *
 * Pure record filtering: no Cloudflare API access.
 *
 * @group unit
 */
class AcquiaHostsTest extends UnitTestCase {

  /**
   * Build a DNS record.
   *
   * @param string $name
   *   The record name.
   * @param string $type
   *   The record type.
   * @param string $content
   *   The record content.
   *
   * @return array
   *   The record.
   */
  private function record(string $name, string $type, string $content): array {
    return ['name' => $name, 'type' => $type, 'content' => $content];
  }

  /**
   * Records that lead to Acquia, directly or by CNAME chain, are found.
   */
  public function testFindsDirectAndChainedRecords(): void {
    $records = [
      $this->record('a.example.edu', 'CNAME', 'acquia-dlb.its.uiowa.edu'),
      $this->record('b.example.edu', 'A', '54.163.225.50'),
      $this->record('c.example.edu', 'CNAME', 'b.example.edu'),
      $this->record('d.example.edu', 'CNAME', 'c.example.edu'),
    ];

    $this->assertSame(
      ['a.example.edu', 'b.example.edu', 'c.example.edu', 'd.example.edu'],
      AcquiaHosts::outsideManifest($records, [])
    );
  }

  /**
   * Manifest hosts, other targets and non-address records are left out.
   */
  public function testSkipsManifestHostsAndOtherTargets(): void {
    $records = [
      $this->record('site.example.edu', 'CNAME', 'acquia-dlb.its.uiowa.edu'),
      $this->record('www.site.example.edu', 'CNAME', 'acquia-dlb.its.uiowa.edu'),
      $this->record('legacy.example.edu', 'CNAME', 'csi-012.its.uiowa.edu'),
      $this->record('uihc.example.edu', 'A', '52.71.120.224'),
      $this->record('txt.example.edu', 'TXT', 'acquia-dlb.its.uiowa.edu'),
    ];

    $this->assertSame(
      ['www.site.example.edu'],
      AcquiaHosts::outsideManifest($records, ['site.example.edu'])
    );
  }

  /**
   * The load balancer record and the drupal environment wildcards are excluded.
   */
  public function testSkipsExcludedNames(): void {
    $records = [
      $this->record('acquia-dlb.its.uiowa.edu', 'A', '54.163.225.50'),
      $this->record('*.dev.drupal.uiowa.edu', 'A', '54.163.225.50'),
      $this->record('*.stage.drupal.uiowa.edu', 'A', '54.163.225.50'),
      $this->record('*.prod.drupal.uiowa.edu', 'A', '54.163.225.50'),
      $this->record('keep.example.edu', 'A', '54.163.225.50'),
    ];

    $this->assertSame(['keep.example.edu'], AcquiaHosts::outsideManifest($records, []));
  }

  /**
   * Names are lowercased, and a CNAME loop does not hang.
   */
  public function testLowercasesAndSurvivesLoops(): void {
    $records = [
      $this->record('Mixed.Example.EDU', 'CNAME', 'ACQUIA-DLB.ITS.UIOWA.EDU'),
      $this->record('x.example.edu', 'CNAME', 'y.example.edu'),
      $this->record('y.example.edu', 'CNAME', 'x.example.edu'),
    ];

    $this->assertSame(['mixed.example.edu'], AcquiaHosts::outsideManifest($records, []));
  }

}
