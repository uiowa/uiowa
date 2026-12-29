<?php

namespace SiteNow\Cloudflare;

use SiteNow\Command\CloudflareProxyCommand;

/**
 * Finds the hostnames in DNS that lead to our Acquia load balancer.
 */
class AcquiaHosts {

  /**
   * Names that lead to Acquia but should not be in the list.
   *
   * The load balancer record itself, and the wildcards for the non-production
   * and default prod environments, which are tracked separately.
   */
  const EXCLUDED = [
    'acquia-dlb.its.uiowa.edu',
    '*.dev.drupal.uiowa.edu',
    '*.stage.drupal.uiowa.edu',
    '*.prod.drupal.uiowa.edu',
  ];

  /**
   * Hostnames that lead to Acquia and are not in the manifest.
   *
   * @param array $records
   *   DNS records from any zone, each with at least "name", "type" and
   *   "content".
   * @param string[] $manifestHosts
   *   The hostnames of every SiteNow site.
   *
   * @return string[]
   *   The hostnames, lowercase and sorted.
   */
  public static function outsideManifest(array $records, array $manifestHosts): array {
    $byName = [];
    foreach ($records as $record) {
      if (in_array($record['type'], ['A', 'AAAA', 'CNAME'], TRUE)) {
        $byName[strtolower($record['name'])][] = strtolower($record['content']);
      }
    }

    $hosts = [];
    foreach ($byName as $name => $contents) {
      foreach ($contents as $content) {
        if (self::leadsToAcquia($byName, $content)) {
          $hosts[$name] = TRUE;
        }
      }
    }

    $hosts = array_diff(array_keys($hosts), $manifestHosts, self::EXCLUDED);
    sort($hosts);

    return $hosts;
  }

  /**
   * Whether a record's content leads to Acquia, directly or through records.
   *
   * @param array $byName
   *   Record contents keyed by lowercase record name.
   * @param string $content
   *   A record's content: a hostname or an IP.
   * @param int $depth
   *   Records followed so far, to stop on a loop.
   *
   * @return bool
   *   TRUE when the chain ends at Acquia.
   */
  private static function leadsToAcquia(array $byName, string $content, int $depth = 0): bool {
    if (in_array($content, CloudflareProxyCommand::ACQUIA_TARGETS, TRUE)) {
      return TRUE;
    }
    if ($depth >= 8) {
      return FALSE;
    }
    foreach ($byName[$content] ?? [] as $next) {
      if (self::leadsToAcquia($byName, $next, $depth + 1)) {
        return TRUE;
      }
    }

    return FALSE;
  }

}
