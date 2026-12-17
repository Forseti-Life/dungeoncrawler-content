<?php

/**
 * @file
 * Bootstrap for dungeoncrawler_content PHPUnit runs.
 */

if (!defined('PHPUNIT_COMPOSER_INSTALL')) {
  define('PHPUNIT_COMPOSER_INSTALL', '/var/www/html/dungeoncrawler/vendor/autoload.php');
}

if (!defined('DRUPAL_ROOT')) {
  define('DRUPAL_ROOT', '/var/www/html/dungeoncrawler/web');
}

umask(0000);

$simpletest_dir = DRUPAL_ROOT . '/sites/simpletest';
if (!is_dir($simpletest_dir) && !mkdir($simpletest_dir, 0777, TRUE)) {
  throw new \RuntimeException("Failed to create simpletest directory: $simpletest_dir");
}

if (!@chmod($simpletest_dir, 0777) && !is_writable($simpletest_dir)) {
  throw new \RuntimeException("Failed to set permissions on simpletest directory: $simpletest_dir");
}

$browser_output_dir = $simpletest_dir . '/browser_output';
if (!is_dir($browser_output_dir) && !mkdir($browser_output_dir, 0777, TRUE)) {
  throw new \RuntimeException("Failed to create browser output directory: $browser_output_dir");
}

if (!@chmod($browser_output_dir, 0777) && !is_writable($browser_output_dir)) {
  throw new \RuntimeException("Failed to set permissions on browser output directory: $browser_output_dir");
}

if (!isset($GLOBALS['namespaces'])) {
  $extension_roots = [
    DRUPAL_ROOT . '/core/modules',
    DRUPAL_ROOT . '/core/profiles',
    DRUPAL_ROOT . '/core/themes',
    DRUPAL_ROOT . '/modules',
    DRUPAL_ROOT . '/profiles',
    DRUPAL_ROOT . '/themes',
  ];
  foreach (scandir(DRUPAL_ROOT . '/sites') as $site) {
    if ($site[0] === '.' || $site === 'simpletest') {
      continue;
    }
    foreach (['modules', 'profiles', 'themes'] as $type) {
      $path = DRUPAL_ROOT . "/sites/$site/$type";
      if (is_dir($path)) {
        $extension_roots[] = realpath($path);
      }
    }
  }
  $extensions = [];
  foreach (array_unique($extension_roots) as $scan_directory) {
    if (!is_dir($scan_directory)) {
      continue;
    }
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveCallbackFilterIterator(
        new \RecursiveDirectoryIterator($scan_directory, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::FOLLOW_SYMLINKS),
        static fn (\SplFileInfo $file): bool => $file->isDir()
          ? !in_array($file->getFilename(), ['vendor', 'node_modules'], TRUE)
          : str_ends_with($file->getFilename(), '.info.yml')
      )
    );
    foreach ($iterator as $file) {
      $extensions[substr($file->getFilename(), 0, -9)] = $file->getPathInfo()->getRealPath();
    }
  }
  $GLOBALS['namespaces'] = [];
  foreach ($extensions as $extension => $dir) {
    if (is_dir($dir . '/src')) {
      $GLOBALS['namespaces']['Drupal\\' . $extension . '\\'][] = $dir . '/src';
    }
    if (is_dir($dir . '/tests/src')) {
      $GLOBALS['namespaces']['Drupal\\Tests\\' . $extension . '\\'][] = $dir . '/tests/src';
    }
  }
}

require_once DRUPAL_ROOT . '/core/tests/bootstrap.php';
