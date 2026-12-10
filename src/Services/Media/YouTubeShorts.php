<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Services\Media;

use RedXerecista\Sports\Cache\MediaFileCache;
use RedXerecista\Sports\Config;

final class YouTubeShorts
{
  private const CACHE_KEY = 'youtube-shorts';
  private const TTL_SECONDS = 3600;
  private const MAX_SHORTS = 12;

  /**
   * @return array{shorts: list<array<string, mixed>>, cached: bool}
   */
  public static function get(bool $force = false): array
  {
    $cached = MediaFileCache::read(self::CACHE_KEY);
    if (!$force && MediaFileCache::isFresh($cached, self::TTL_SECONDS) && is_array($cached['payload'] ?? null)) {
      $payload = $cached['payload'];
      $shorts = is_array($payload['shorts'] ?? null) ? $payload['shorts'] : [];
      return ['shorts' => array_values($shorts), 'cached' => true];
    }

    $shorts = [];
    try {
      $shorts = self::fetchShorts();
    } catch (\Throwable) {
      if (is_array($cached['payload']['shorts'] ?? null) && $cached['payload']['shorts'] !== []) {
        return ['shorts' => array_values($cached['payload']['shorts']), 'cached' => true];
      }
    }

    if ($shorts === [] && is_array($cached['payload']['shorts'] ?? null)) {
      return ['shorts' => array_values($cached['payload']['shorts']), 'cached' => true];
    }

    MediaFileCache::write(self::CACHE_KEY, ['shorts' => $shorts]);
    return ['shorts' => $shorts, 'cached' => false];
  }

  /** @return list<array<string, mixed>> */
  private static function fetchShorts(): array
  {
    $candidates = [
      Config::youtubeShortsUrl(),
      'https://www.youtube.com/channel/' . Config::youtubeChannelId() . '/shorts',
      'https://www.youtube.com/@RedXerecista/shorts',
    ];

    foreach (array_values(array_unique($candidates)) as $url) {
      try {
        $html = YouTubeHtml::fetch($url);
        $fromData = self::parseYtInitialData($html);
        if ($fromData !== []) {
          return $fromData;
        }
        $fromIds = self::parseShortIdsFromHtml($html);
        if ($fromIds !== []) {
          return $fromIds;
        }
      } catch (\Throwable) {
        // Try next.
      }
    }

    return [];
  }

  /** @return list<array<string, mixed>> */
  private static function parseYtInitialData(string $html): array
  {
    $data = YouTubeHtml::extractYtInitialData($html);
    if ($data === null) {
      return [];
    }

    $found = [];
    $seen = [];
    self::walk($data, 0, $found, $seen);
    return array_slice($found, 0, self::MAX_SHORTS);
  }

  /**
   * @param mixed $node
   * @param list<array<string, mixed>> $found
   * @param array<string, true> $seen
   */
  private static function walk(mixed $node, int $depth, array &$found, array &$seen): void
  {
    if ($node === null || $depth > 40) {
      return;
    }
    if (is_array($node)) {
      if (isset($node['shortsLockupViewModel']) && is_array($node['shortsLockupViewModel'])) {
        $model = $node['shortsLockupViewModel'];
        $videoId = self::videoIdFromModel($model);
        if ($videoId !== null && !isset($seen[$videoId])) {
          $title = self::cleanAccessibilityTitle(
            isset($model['accessibilityText']) && is_string($model['accessibilityText'])
              ? $model['accessibilityText']
              : $videoId,
          );
          $thumbRoot = isset($model['thumbnailViewModel']) && is_array($model['thumbnailViewModel'])
            ? $model['thumbnailViewModel']
            : $model;
          $seen[$videoId] = true;
          $found[] = [
            'id' => 'short-' . $videoId,
            'videoId' => $videoId,
            'title' => $title,
            'label' => self::shortStoryLabel($title),
            'thumbnailUrl' => self::thumbnailFromModel($thumbRoot, $videoId),
            'url' => 'https://www.youtube.com/shorts/' . $videoId,
          ];
        }
        return;
      }

      $isList = array_is_list($node);
      foreach ($node as $value) {
        self::walk($value, $depth + 1, $found, $seen);
        if (!$isList && count($found) >= self::MAX_SHORTS) {
          return;
        }
      }
    }
  }

  /** @param array<string, mixed> $model */
  private static function videoIdFromModel(array $model): ?string
  {
    $onTap = isset($model['onTap']) && is_array($model['onTap']) ? $model['onTap'] : null;
    $command = is_array($onTap) && isset($onTap['innertubeCommand']) && is_array($onTap['innertubeCommand'])
      ? $onTap['innertubeCommand']
      : null;
    $reel = is_array($command) && isset($command['reelWatchEndpoint']) && is_array($command['reelWatchEndpoint'])
      ? $command['reelWatchEndpoint']
      : null;
    if (is_array($reel) && isset($reel['videoId']) && is_string($reel['videoId']) && strlen($reel['videoId']) >= 6) {
      return $reel['videoId'];
    }
    $meta = is_array($command) && isset($command['commandMetadata']) && is_array($command['commandMetadata'])
      ? $command['commandMetadata']
      : null;
    $web = is_array($meta) && isset($meta['webCommandMetadata']) && is_array($meta['webCommandMetadata'])
      ? $meta['webCommandMetadata']
      : null;
    if (is_array($web) && isset($web['url']) && is_string($web['url']) && preg_match('/\/shorts\/([\w-]{11})/', $web['url'], $m)) {
      return $m[1];
    }
    if (isset($model['entityId']) && is_string($model['entityId'])) {
      $fromEntity = preg_replace('/^shorts-shelf-item-/', '', $model['entityId']) ?? '';
      if (preg_match('/^[\w-]{11}$/', $fromEntity)) {
        return $fromEntity;
      }
    }
    return null;
  }

  /** @param array<string, mixed> $model */
  private static function thumbnailFromModel(array $model, string $videoId): string
  {
    $nested = isset($model['thumbnailViewModel']) && is_array($model['thumbnailViewModel'])
      ? $model['thumbnailViewModel']
      : null;
    $image = null;
    if (is_array($nested) && isset($nested['image']) && is_array($nested['image'])) {
      $image = $nested['image'];
    } elseif (isset($model['image']) && is_array($model['image'])) {
      $image = $model['image'];
    }
    $sources = is_array($image) && isset($image['sources']) && is_array($image['sources'])
      ? $image['sources']
      : [];
    usort($sources, static function ($a, $b): int {
      $aw = is_array($a) && isset($a['width']) ? (int) $a['width'] : 0;
      $bw = is_array($b) && isset($b['width']) ? (int) $b['width'] : 0;
      return $bw <=> $aw;
    });
    $best = $sources[0] ?? null;
    if (is_array($best) && isset($best['url']) && is_string($best['url']) && $best['url'] !== '') {
      return $best['url'];
    }
    return 'https://i.ytimg.com/vi/' . $videoId . '/hqdefault.jpg';
  }

  private static function cleanAccessibilityTitle(string $raw): string
  {
    $title = preg_replace('/\s*-\s*reproducir Short\s*$/i', '', $raw) ?? $raw;
    $title = preg_replace('/,\s*[\d.,\s]+\s*visualizaciones\s*$/i', '', $title) ?? $title;
    return trim($title);
  }

  public static function shortStoryLabel(string $title): string
  {
    if (str_contains($title, '|')) {
      $parts = explode('|', $title);
      $afterPipe = trim((string) end($parts));
      $base = $afterPipe !== '' ? $afterPipe : $title;
    } else {
      $base = trim(preg_replace('/[«»""]/u', '', $title) ?? $title);
    }
    if (mb_strlen($base) <= 12) {
      return $base;
    }
    return rtrim(mb_substr($base, 0, 11)) . '…';
  }

  /** @return list<array<string, mixed>> */
  private static function parseShortIdsFromHtml(string $html): array
  {
    if (!preg_match_all('/\/shorts\/([\w-]{11})/', $html, $matches)) {
      return [];
    }
    $unique = array_values(array_unique($matches[1]));
    $out = [];
    foreach (array_slice($unique, 0, self::MAX_SHORTS) as $videoId) {
      $out[] = [
        'id' => 'short-' . $videoId,
        'videoId' => $videoId,
        'title' => 'Short ' . $videoId,
        'label' => 'Short',
        'thumbnailUrl' => 'https://i.ytimg.com/vi/' . $videoId . '/hqdefault.jpg',
        'url' => 'https://www.youtube.com/shorts/' . $videoId,
      ];
    }
    return $out;
  }
}
