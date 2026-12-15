<?php

namespace Uiowa\Tests\PHPUnit\Unit;

use Drupal\Tests\UnitTestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Yaml\Yaml;
use SiteNow\Utility\Multisite;

/**
 * Basic file system tests for application integrity.
 *
 * @group unit
 */
class FilesystemTest extends UnitTestCase {

  /**
   * Each app should have a Drush alias.
   */
  public function testAppDrushAliasesExist() {
    $config = Yaml::parseFile($this->root . '/../sitenow/applications.yml');

    foreach ($config['applications'] as $application => $attrs) {
      $this->assertFileExists($this->root . "/../drush/sites/{$application}.site.yml");
    }
  }

  /**
   * Each local Drush alias should have a correct Drupal root.
   */
  public function testLocalAliasesDrupalRoot() {
    $finder = new Finder();

    $files = $finder
      ->in($this->root . '/../drush/sites/')
      ->files()
      ->depth('< 1')
      ->notName('README.md')
      ->sortByName();

    foreach ($files->getIterator() as $file) {
      $config = Yaml::parse((string) file_get_contents($file->getRealPath()));
      $this->assertEquals('/var/www/html/docroot', $config['local']['root'], "$file");
    }
  }

  /**
   * Test that app aliases do not have a files path set.
   */
  public function testAppAliasesDoNotHaveFilesPath() {
    $config = Yaml::parseFile($this->root . '/../sitenow/applications.yml');

    foreach ($config['applications'] as $app => $attrs) {
      $config = Yaml::parse((string) file_get_contents($this->root . "/../drush/sites/$app.site.yml"));

      foreach (['local', 'dev', ' test', 'prod'] as $env) {
        if (isset($config[$env]['paths'])) {
          $this->assertArrayNotHasKey('files', $config[$env]['paths']);
        }
      }
    }
  }

  /**
   * Test that the robots.txt file does not exist.
   */
  public function testRobotsTxtDoesNotExist() {
    $this->assertFileDoesNotExist($this->root . '/robots.txt');
  }

  /**
   * Test sites.php entries exist.
   *
   * @throws \Exception
   */
  public function testDirectoryAliasesExist() {
    $sites = Multisite::getAllSites($this->root . '/..');
    $haystack = file_get_contents($this->root . '/sites/sites.php');

    foreach ($sites as $site) {
      $id = Multisite::getIdentifier("https://{$site}");
      $local = Multisite::getInternalDomains($id)['local'];
      $dev = Multisite::getInternalDomains($id)['dev'];
      $test = Multisite::getInternalDomains($id)['test'];
      $prod = Multisite::getInternalDomains($id)['prod'];

      $needle = <<<EOD
\$sites['$local'] = '$site';
\$sites['$dev'] = '$site';
\$sites['$test'] = '$site';
\$sites['$prod'] = '$site';
EOD;
      $this->assertStringContainsString($needle, $haystack);
    }
  }

  /**
   * Test that the installer and update.php paths are blocked.
   *
   * @see SA-CORE-2026-017
   */
  public function testInstallPathsBlocked() {
    $file = $this->root . '/.htaccess';
    $this->assertFileExists($file);
    $haystack = file_get_contents($file);

    $needle = 'RewriteRule ^(core/)?(install|update)\.php(/|$) - [R=404,L]';
    $this->assertStringContainsString($needle, $haystack);

    $composer = json_decode(file_get_contents($this->root . '/../composer.json'), TRUE);

    foreach (['post-install-cmd', 'post-update-cmd'] as $event) {
      $this->assertContains('rm -f docroot/core/install.php', $composer['scripts'][$event]);
    }
  }

  /**
   * Test that multisite files exist and that the per-site config is correct.
   *
   * @throws \Exception
   */
  public function testMultisiteFiles() {
    $sites = Multisite::getAllSites($this->root . '/..');

    foreach ($sites as $site) {
      $path = $this->root . "/../docroot/sites/{$site}";

      $this->assertFileExists("{$path}/drs/config.yml");
      $this->assertFileExists("{$path}/default.local.drush.yml");
      $this->assertFileExists("{$path}/default.settings.php");
      $this->assertFileExists("{$path}/settings.php");
      $this->assertFileExists("{$path}/settings/default.includes.settings.php");
      $this->assertFileExists("{$path}/settings/default.local.settings.php");

      $id = Multisite::getIdentifier("//{$site}");
      $local = Multisite::getInternalDomains($id)['local'];

      // Test per-site config.
      $yaml = Yaml::parse(file_get_contents("{$path}/drs/config.yml"));
      $db = $yaml['drupal']['db']['database'];

      $this->assertEquals(Multisite::getDatabaseName($site), $db);
      $this->assertEquals($local, $yaml['project']['local']['hostname']);
      $this->assertEquals($site, $yaml['project']['human_name']);
      $this->assertEquals($id, $yaml['project']['machine_name']);
      $this->assertEquals('https', $yaml['project']['local']['protocol']);
      $this->assertEquals('self', $yaml['drush']['aliases']['local']);

      $needle = <<<EOD
\$ah_group = getenv('AH_SITE_GROUP');

if (file_exists('/var/www/site-php')) {
  require "/var/www/site-php/{\$ah_group}/{$db}-settings.inc";
}

require DRUPAL_ROOT . "/../vendor/acquia/drupal-recommended-settings/settings/acquia-recommended.settings.php";
EOD;

      $file = "{$path}/settings.php";
      $this->assertFileExists($file);
      $haystack = file_get_contents($file);
      $this->assertStringContainsString($needle, $haystack);

      // Test Drush aliases.
      $yaml = Yaml::parseFile($this->root . "/../drush/sites/{$id}.site.yml");
      $expected_files_path = "sites/{$site}/files";

      foreach (['local', 'dev', 'test', 'prod'] as $env) {
        if (isset($yaml[$env]['paths'], $yaml[$env]['paths']['files'])) {
          $this->assertEquals($expected_files_path, $yaml[$env]['paths']['files']);
        }
      }
    }
  }

  /**
   * Test that a private file scheme split exists for every default public one.
   */
  public function testFilesScheme() {
    $finder = new Finder();

    $default_config = $finder
      ->in($this->root . '/../config/default')
      ->files()
      ->depth('< 1')
      ->notName(['README.md', 'README.txt', '.htaccess'])
      ->sortByName();

    foreach ($default_config->getIterator() as $default_config_file) {
      $default = Yaml::parseFile($default_config_file->getRealPath());
      $default_config_file_name = $default_config_file->getRelativePathname();
      $patch_config_file = $this->root . "/../config/features/sitenow_intranet/config_split.patch.{$default_config_file_name}";

      if (isset($default['settings']['uri_scheme']) &&  $default['settings']['uri_scheme'] == 'public') {
        $this->assertFileExists($patch_config_file);
        $patch_config = Yaml::parseFile($patch_config_file);
        $this->assertEquals('private', $patch_config['adding']['settings']['uri_scheme']);
      }
      elseif (isset($default['default_scheme']) && $default['default_scheme'] == 'public') {
        $this->assertFileExists($patch_config_file);
        $patch_config = Yaml::parseFile($patch_config_file);
        $this->assertEquals('private', $patch_config['adding']['default_scheme']);
      }
      elseif (isset($default['source_configuration']['thumbnails_directory']) && $default['source_configuration']['thumbnails_directory'] == 'public://oembed_thumbnails') {
        $this->assertFileExists($patch_config_file);
        $patch_config = Yaml::parseFile($patch_config_file);
        $this->assertEquals('private://oembed_thumbnails', $patch_config['adding']['source_configuration']['thumbnails_directory']);
      }
      elseif (isset($default['icon_base_uri']) && $default['icon_base_uri'] == 'public://media-icons/generic') {
        $this->assertFileExists($patch_config_file);
        $patch_config = Yaml::parseFile($patch_config_file);
        $this->assertEquals('private://media-icons/generic', $patch_config['adding']['icon_base_uri']);
      }
    }
  }

}
