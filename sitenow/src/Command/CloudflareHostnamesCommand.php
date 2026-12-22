<?php

namespace SiteNow\Command;

use SiteNow\Cloudflare\CloudflareApi;
use SiteNow\Cloudflare\AcquiaHosts;
use SiteNow\Config\Credentials;
use SiteNow\Plan\Check;
use SiteNow\Plan\CheckResult;
use SiteNow\Plan\CheckStatus;
use SiteNow\Plan\CommonChecks;
use SiteNow\Plan\Plan;
use SiteNow\Plan\PlanTrait;
use SiteNow\Traits\SiteNowCommandsTrait;
use SiteNow\Traits\SyncsCloudflareLists;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Keeps the Cloudflare hostname lists in step with the manifest and DNS.
 */
#[AsCommand(
  name: 'cloudflare:hostnames',
  description: 'Set the sitenow_hosts list to the manifest and the acquia_other_hosts list to other hostnames that point at Acquia.',
)]
class CloudflareHostnamesCommand extends Command {

  use SiteNowCommandsTrait;
  use SyncsCloudflareLists;
  use PlanTrait;
  use CommonChecks;

  // Machine names recorded in validation results.
  const CHECK_CLOUDFLARE_TOKEN = 'has_cloudflare_token';
  const CHECK_CLOUDFLARE_ACCOUNT = 'has_cloudflare_account_id';
  const CHECK_MANIFEST_HOSTS = 'manifest_has_hosts';
  const CHECK_CLOUDFLARE_LISTS = 'cloudflare_lists_access';

  /**
   * Where the restore copy of acquia_other_hosts lives, from the repo root.
   *
   * One hostname per line, the format the Cloudflare dashboard imports. The
   * manifest is the restore copy for sitenow_hosts.
   */
  const RESTORE_COPY = 'sitenow/cloudflare/acquia_other_hosts.csv';

  /**
   * Constructs the command.
   *
   * @param string $repoRoot
   *   Absolute path to the repository root.
   */
  public function __construct(
    private string $repoRoot = '',
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this
      ->addOption('dry-run', NULL, InputOption::VALUE_NONE, 'Report what would change and exit, changing nothing.')
      ->addOption('yes', 'y', InputOption::VALUE_NONE, 'Proceed without prompting.');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $io = new SymfonyStyle($input, $output);

    if (!$this->requireManifest($io)) {
      return Command::FAILURE;
    }

    $plan = $this->decide($io);

    if (!$plan->failed() && !$plan->steps()) {
      $this->renderPlan($io, $plan->title, $plan->summary, $plan->validation);
      $io->writeln('The lists already match the manifest and DNS.');
      return Command::SUCCESS;
    }

    return $this->executePlan($io, $plan, [
      'dry-run' => $input->getOption('dry-run'),
      'yes' => $input->getOption('yes'),
    ]);
  }

  /**
   * Produce the plan: validation, and on pass the steps to run.
   *
   * @param \Symfony\Component\Console\Style\SymfonyStyle $io
   *   The console output, for the DNS scan progress line.
   *
   * @return \SiteNow\Plan\Plan
   *   The plan.
   */
  private function decide(SymfonyStyle $io): Plan {
    $title = 'cloudflare:hostnames';
    $token = $this->credentials()->cloudflareToken();
    $account = $this->credentials()->cloudflareAccountId();
    $manifest = $this->manifestHosts();

    $validation = $this->runChecks([
      $this->checkHostShell(),
      new Check(self::CHECK_CLOUDFLARE_TOKEN, fn(): CheckResult => $token
        ? CheckResult::pass()
        : CheckResult::fail('Cloudflare token not found. Set cloudflare.token in ' . Credentials::defaultPath() . '.')),
      new Check(self::CHECK_CLOUDFLARE_ACCOUNT, fn(): CheckResult => $account
        ? CheckResult::pass()
        : CheckResult::fail('Cloudflare account ID not found. Set cloudflare.account_id in ' . Credentials::defaultPath() . '.')),
      new Check(self::CHECK_MANIFEST_HOSTS, fn(): CheckResult => $manifest
        ? CheckResult::pass()
        : CheckResult::fail('The manifest has no hosts. Refusing to empty the lists.')),
    ]);

    if ($validation['overall'] === CheckStatus::Fail) {
      return new Plan($title, [], $validation);
    }

    // Reach Cloudflare once, and turn a missing permission or list into
    // guidance rather than a stack trace.
    $api = new CloudflareApi($token);
    try {
      $current = [
        CloudflareApi::SITENOW_LIST => $api->listHostnames($account, CloudflareApi::SITENOW_LIST),
        CloudflareApi::OTHER_LIST => $api->listHostnames($account, CloudflareApi::OTHER_LIST),
      ];
      $io->getErrorStyle()->writeln('<comment>Scanning DNS in every zone...</comment>');
      $wanted = [
        CloudflareApi::SITENOW_LIST => $manifest,
        CloudflareApi::OTHER_LIST => AcquiaHosts::outsideManifest($api->addressRecords(), $manifest),
      ];
    }
    catch (\RuntimeException $e) {
      $error = "{$e->getMessage()} The token needs Account > Account Filter Lists > Edit for the university account.";
      $validation = $this->mergeValidation($validation, $this->runChecks([
        new Check(self::CHECK_CLOUDFLARE_LISTS, fn(): CheckResult => CheckResult::fail($error)),
      ]));
      return new Plan($title, [], $validation);
    }

    $summary = [];
    $changed = [];
    foreach ($wanted as $name => $hosts) {
      $add = count(array_diff($hosts, $current[$name]));
      $remove = count(array_diff($current[$name], $hosts));
      $summary[] = [
        'label' => $name,
        'value' => sprintf('%d now, %d after (add %d, remove %d)', count($current[$name]), count($hosts), $add, $remove),
      ];
      if ($add || $remove) {
        $changed[] = $name;
      }
    }

    $plan = new Plan($title, [], $validation, $summary);

    foreach ($changed as $name) {
      $plan->addStep(
        sprintf('Set %s to %s hostnames', $name, number_format(count($wanted[$name]))),
        function (SymfonyStyle $io) use ($api, $account, $name, $wanted): void {
          $api->setHostnames($account, $name, $wanted[$name]);
          $io->writeln("Updated {$name}");
        }
      );
    }

    $copy = "{$this->repoRoot}/" . self::RESTORE_COPY;
    $contents = implode("\n", $wanted[CloudflareApi::OTHER_LIST]) . "\n";
    if (!is_file($copy) || file_get_contents($copy) !== $contents) {
      $plan->addStep(
        'Save the restore copy to <info>' . self::RESTORE_COPY . '</info>',
        function () use ($copy, $contents): void {
          if (!is_dir(dirname($copy))) {
            mkdir(dirname($copy), 0755, TRUE);
          }
          file_put_contents($copy, $contents);
        }
      );
    }

    return $plan;
  }

}
