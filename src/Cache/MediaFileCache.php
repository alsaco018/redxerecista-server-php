<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Cache;

use RedXerecista\Sports\Config;

/**
 * Simple JSON file cache with TTL for media API responses.
 */
final class MediaFileCache
{
  /**
   * @return array{payload: mixed, fetchedAt: int}|null
   */
  public static function read(string $key): ?array
  {
    CacheStore::ensureDataDirs();
    $path = self::path($key);
    if (!is_file($path)) {
      return null;
    }
    try {
      $raw = file_get_contents($path);
      if ($raw === false || $raw === '') {
        return null;
      }
      $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
      if (!is_array($decoded) || !isset($decoded['fetchedAt']) || !array_key_exists('payload', $decoded)) {
        return null;
      }
      return [
        'payload' => $decoded['payload'],
        'fetchedAt' => (int) $decoded['fetchedAt'],
      ];
    } catch (\Throwable) {
      return null;
    }
  }

  public static function isFresh(?array $envelope, int $ttlSeconds): bool
  {
    if ($envelope === null) {
      return false;
    }
    return (time() - (int) $envelope['fetchedAt']) < $ttlSeconds;
  }

  /** @param mixed $payload */
  public static function write(string $key, $payload): void
  {
    CacheStore::ensureDataDirs();
    $path = self::path($key);
    $tmp = $path . '.tmp';
    $json = json_encode(
      [
        'fetchedAt' => time(),
        'payload' => $payload,
      ],
      JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
    );
    if ($json === false) {
      throw new \RuntimeException('Unable to encode media cache for ' . $key);
    }
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
      throw new \RuntimeException('Unable to write media cache for ' . $key);
    }
    if (!rename($tmp, $path)) {
      @unlink($tmp);
      throw new \RuntimeException('Unable to commit media cache for ' . $key);
    }
  }

  private static function path(string $key): string
  {
    $safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', $key) ?? 'media';
    return Config::cacheDir() . '/media-' . $safe . '.json';
  }
}
