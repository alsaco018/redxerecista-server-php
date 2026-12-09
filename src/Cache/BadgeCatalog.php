<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Cache;

use RedXerecista\Sports\Config;
use RedXerecista\Sports\Utils\Teams;

/**
 * Committed crest catalog under data/assets/badges/ (PNG + catalog.json).
 * Used when La Preferente is unreachable (e.g. VPS IP blocked with HTTP 403).
 */
final class BadgeCatalog
{
  public static function catalogFile(): string
  {
    return Config::badgesDir() . '/catalog.json';
  }

  /**
   * @param list<array<string, mixed>> $badges
   * @return list<array<string, mixed>>
   */
  public static function withPublicBase(array $badges): array
  {
    $base = Config::publicBaseUrl();
    $out = [];
    foreach ($badges as $badge) {
      if (!is_array($badge) || !isset($badge['id'])) {
        continue;
      }
      $fileName = self::fileNameFromBadge($badge);
      if ($fileName === null) {
        $out[] = $badge;
        continue;
      }
      $badge['publicUrl'] = $base . '/assets/badges/' . $fileName;
      $badge['localPath'] = Config::badgesDir() . '/' . $fileName;
      $out[] = $badge;
    }
    return $out;
  }

  /**
   * @return list<array<string, mixed>>
   */
  public static function load(): array
  {
    $file = self::catalogFile();
    if (!is_file($file)) {
      return [];
    }

    try {
      $raw = file_get_contents($file);
      if ($raw === false) {
        return [];
      }
      $parsed = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    } catch (\Throwable) {
      return [];
    }

    if (!is_array($parsed)) {
      return [];
    }

    $base = Config::publicBaseUrl();
    $badges = [];
    foreach ($parsed as $entry) {
      if (!is_array($entry) || !isset($entry['id'], $entry['name'], $entry['file'])) {
        continue;
      }
      $fileName = basename((string) $entry['file']);
      if ($fileName === '' || $fileName === '.' || $fileName === '..') {
        continue;
      }
      $localPath = Config::badgesDir() . '/' . $fileName;
      if (!is_file($localPath)) {
        continue;
      }
      $name = (string) $entry['name'];
      $badges[] = [
        'id' => (string) $entry['id'],
        'name' => $name,
        'displayName' => isset($entry['displayName'])
          ? (string) $entry['displayName']
          : Teams::displayTeamName($name),
        'sourceUrl' => isset($entry['sourceUrl']) ? (string) $entry['sourceUrl'] : null,
        'localPath' => $localPath,
        'publicUrl' => $base . '/assets/badges/' . $fileName,
        'contentHash' => isset($entry['contentHash']) ? (string) $entry['contentHash'] : null,
        'updatedAt' => gmdate('Y-m-d\TH:i:s.000\Z'),
        'fromCatalog' => true,
      ];
    }

    return $badges;
  }

  /**
   * Prefer runtime cache badges; fall back to committed catalog.
   *
   * @param list<array<string, mixed>> $existing
   * @return list<array<string, mixed>>
   */
  public static function resolve(array $existing): array
  {
    if ($existing !== []) {
      return self::withPublicBase($existing);
    }
    return self::load();
  }

  /**
   * @param array<string, mixed> $badge
   */
  private static function fileNameFromBadge(array $badge): ?string
  {
    if (isset($badge['localPath']) && is_string($badge['localPath']) && $badge['localPath'] !== '') {
      $base = basename($badge['localPath']);
      if ($base !== '' && $base !== '.' && $base !== '..') {
        return $base;
      }
    }
    if (isset($badge['publicUrl']) && is_string($badge['publicUrl'])) {
      $path = parse_url($badge['publicUrl'], PHP_URL_PATH);
      if (is_string($path) && $path !== '') {
        $base = basename($path);
        if ($base !== '' && $base !== '.' && $base !== '..') {
          return $base;
        }
      }
    }
    if (isset($badge['id']) && is_string($badge['id']) && $badge['id'] !== '') {
      $candidate = $badge['id'] . '.png';
      if (is_file(Config::badgesDir() . '/' . $candidate)) {
        return $candidate;
      }
    }
    return null;
  }
}
