<?php

namespace SiteNow\Traits;

use SiteNow\Cloudflare\CloudflareApi;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Brings the Cloudflare hostname lists up to date from a command.
 *
 * Expects the using class to also use SiteNowCommandsTrait.
 */
trait SyncsCloudflareLists {

  /**
   * Every hostname in the manifest, lowercase, unique and sorted.
   *
   * @return string[]
   *   The hostnames.
   */
  protected function manifestHosts(): array {
    $hosts = [];
    foreach ($this->manifest() as $app_hosts) {
      foreach ((array) $app_hosts as $host) {
        $hosts[] = strtolower(trim($host));
      }
    }
    $hosts = array_unique(array_filter($hosts));
    sort($hosts);

    return $hosts;
  }

  /**
   * Overwrite the sitenow_hosts list from the manifest, or warn and carry on.
   *
   * For use inside another command's plan, where Cloudflare being unreachable
   * must not fail the run. The next sync catches up. It leaves
   * acquia_other_hosts alone: that list comes from a slow DNS scan, so only
   * ./sn cloudflare:hostnames updates it.
   *
   * @param \Symfony\Component\Console\Style\SymfonyStyle $io
   *   The console output.
   */
  protected function syncCloudflareLists(SymfonyStyle $io): void {
    $credentials = $this->credentials();
    $token = $credentials->cloudflareToken();
    $account = $credentials->cloudflareAccountId();

    if (!$token || !$account) {
      $io->warning('Cloudflare list not updated: set cloudflare.token and cloudflare.account_id in ~/.sitenow/credentials.yml, then run ./sn cloudflare:hostnames');
      return;
    }

    try {
      $hosts = $this->manifestHosts();
      (new CloudflareApi($token))->setHostnames($account, CloudflareApi::SITENOW_LIST, $hosts);
      $io->writeln(sprintf('Updated %s: %s hostnames', CloudflareApi::SITENOW_LIST, number_format(count($hosts))));
    }
    catch (\RuntimeException $e) {
      $io->warning("Cloudflare list not updated: {$e->getMessage()} Run ./sn cloudflare:hostnames to update it.");
    }
  }

}
