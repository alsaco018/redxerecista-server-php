<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Cache;

use RedXerecista\Sports\Config;

/**
 * Cross-process scrape lock for shared hosting (CLI cron + HTTP trigger).
 */
final class ScrapeLock
{
  private const STALE_SECONDS = 600;

  /** @var resource|null */
  private static $handle = null;

  public static function isRunning(): bool
  {
    $path = Config::scrapeLockFile();
    if (!is_file($path)) {
      return false;
    }
    $mtime = filemtime($path);
    if ($mtime !== false && (time() - $mtime) > self::STALE_SECONDS) {
      @unlink($path);
      return false;
    }
    return true;
  }

  public static function acquire(): bool
  {
    CacheStore::ensureDataDirs();
    $path = Config::scrapeLockFile();
    $handle = fopen($path, 'c+');
    if ($handle === false) {
      return false;
    }
    if (!flock($handle, LOCK_EX | LOCK_NB)) {
      fclose($handle);
      return false;
    }
    ftruncate($handle, 0);
    fwrite($handle, (string) getmypid());
    fflush($handle);
    self::$handle = $handle;
    return true;
  }

  public static function release(): void
  {
    if (self::$handle === null) {
      return;
    }
    flock(self::$handle, LOCK_UN);
    fclose(self::$handle);
    self::$handle = null;
    @unlink(Config::scrapeLockFile());
  }
}
