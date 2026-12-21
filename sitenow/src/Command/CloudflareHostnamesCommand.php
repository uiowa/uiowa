<?php

namespace SiteNow\Command;

use SiteNow\Cloudflare\CloudflareApi;
use SiteNow\Config\Credentials;
use SiteNow\Plan\Check;
use SiteNow\Plan\CheckResult;
use SiteNow\Plan\CheckStatus;
use SiteNow\Plan\CommonChecks;
use SiteNow\Plan\Plan;
use SiteNow\Plan\PlanTrait;
use SiteNow\Traits\SiteNowCommandsTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Keeps the Cloudflare list of SiteNow hostnames in step with the manifest.
 */
#[AsCommand(
  name: 'cloudflare:hostnames',
  description: 'Make the Cloudflare hostname list of SiteNow sites match the manifest.',
)]
class CloudflareHostnamesCommand extends Command {

  use SiteNowCommandsTrait;
  use PlanTrait;
  use CommonChecks;

  // Machine names recorded in validation results.
  const CHECK_CLOUDFLARE_TOKEN = 'has_cloudflare_token';
  const CHECK_CLOUDFLARE_ACCOUNT = 'has_cloudflare_account_id';
  const CHECK_MANIFEST_HOSTS = 'manifest_has_hosts';
  const CHECK_CLOUDFLARE_LISTS = 'cloudflare_lists_access';
  const CHECK_LIST_EXISTS = 'list_exists';

  /**
   * The Cloudflare list that holds every manifest hostname.
   */
  const LIST_NAME = 'sitenow_hosts';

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

    $plan = $this->decide();

    if (!$plan->failed() && !$plan->steps()) {
      $this->renderPlan($io, $plan->title, $plan->summary, $plan->validation);
      $io->writeln('The list already matches the manifest.');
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
   * @return \SiteNow\Plan\Plan
   *   The plan.
   */
  private function decide(): Plan {
    $title = 'cloudflare:hostnames ' . self::LIST_NAME;
    $token = $this->credentials()->cloudflareToken();
    $account = $this->credentials()->cloudflareAccountId();
    $wanted = $this->manifestHosts();

    $validation = $this->runChecks([
      $this->checkHostShell(),
      new Check(self::CHECK_CLOUDFLARE_TOKEN, fn(): CheckResult => $token
        ? CheckResult::pass()
        : CheckResult::fail('Cloudflare token not found. Set cloudflare.token in ' . Credentials::defaultPath() . '.')),
      new Check(self::CHECK_CLOUDFLARE_ACCOUNT, fn(): CheckResult => $account
        ? CheckResult::pass()
        : CheckResult::fail('Cloudflare account ID not found. Set cloudflare.account_id in ' . Credentials::defaultPath() . '.')),
      new Check(self::CHECK_MANIFEST_HOSTS, fn(): CheckResult => $wanted
        ? CheckResult::pass()
        : CheckResult::fail('The manifest has no hosts. Refusing to empty the list.')),
    ]);

    if ($validation['overall'] === CheckStatus::Fail) {
      return new Plan($title, [], $validation);
    }

    $api = new CloudflareApi($token);
    $list = $current = NULL;
    $error = NULL;
    try {
      $list = $api->findList($account, self::LIST_NAME);
      $current = $list ? $api->listHostnames($account, $list['id']) : [];
    }
    catch (\RuntimeException $e) {
      $error = $e->getMessage();
    }

    $validation = $this->mergeValidation($validation, $this->runChecks([
      new Check(self::CHECK_CLOUDFLARE_LISTS, fn(): CheckResult => $error === NULL
        ? CheckResult::pass()
        : CheckResult::fail("{$error} The token needs Account > Account Filter Lists > Edit for the university account.")),
    ]));

    if ($error === NULL) {
      $validation = $this->mergeValidation($validation, $this->runChecks([
        new Check(self::CHECK_LIST_EXISTS, fn(): CheckResult => $list
          ? CheckResult::pass()
          : CheckResult::fail('No hostname list named ' . self::LIST_NAME . ' in the account. Create it in the Cloudflare dashboard under Manage Account > Configurations > Lists.')),
      ]));
    }

    if ($error !== NULL || !$list) {
      return new Plan($title, [], $validation);
    }

    $add = array_values(array_diff($wanted, $current));
    $remove = array_values(array_diff($current, $wanted));
    $changed = count($add) + count($remove);

    $summary = [
      ['label' => 'List', 'value' => self::LIST_NAME],
      ['label' => 'Manifest', 'value' => count($wanted) . ' hostnames'],
      ['label' => 'In Cloudflare', 'value' => count($current) . ' hostnames'],
      ['label' => 'To add', 'value' => count($add)],
      ['label' => 'To remove', 'value' => count($remove)],
    ];

    $plan = new Plan($title, [], $validation, $summary);
    if ($plan->failed()) {
      return $plan;
    }

    if ($changed) {
      $plan->addStep(sprintf('Set the list to the %s manifest hostnames', number_format(count($wanted))), function (SymfonyStyle $io) use ($api, $account, $list, $wanted): void {
        $api->replaceHostnames($account, $list['id'], $wanted);
        $io->writeln('List updated: ' . count($wanted) . ' hostnames');
      });
    }

    return $plan;
  }

  /**
   * Every hostname in the manifest, lowercase, unique and sorted.
   *
   * @return string[]
   *   The hostnames.
   */
  private function manifestHosts(): array {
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

}
