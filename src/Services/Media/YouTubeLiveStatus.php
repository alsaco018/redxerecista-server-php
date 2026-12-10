<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Services\Media;

use RedXerecista\Sports\Cache\MediaFileCache;
use RedXerecista\Sports\Config;

final class YouTubeLiveStatus
{
  private const CACHE_KEY = 'youtube-live';
  private const TTL_SECONDS = 60;

  /** @return array{isLive: bool, videoId: ?string, watchUrl: ?string, title: ?string} */
  public static function offline(): array
  {
    return [
      'isLive' => false,
      'videoId' => null,
      'watchUrl' => null,
      'title' => null,
    ];
  }

  /**
   * @return array{isLive: bool, videoId: ?string, watchUrl: ?string, title: ?string, cached: bool}
   */
  public static function get(bool $force = false): array
  {
    $cached = MediaFileCache::read(self::CACHE_KEY);
    if (!$force && MediaFileCache::isFresh($cached, self::TTL_SECONDS) && is_array($cached['payload'] ?? null)) {
      /** @var array{isLive: bool, videoId: ?string, watchUrl: ?string, title: ?string} $payload */
      $payload = $cached['payload'];
      return $payload + ['cached' => true];
    }

    $result = self::offline();
    try {
      $result = self::fetchLive();
    } catch (\Throwable) {
      if (is_array($cached['payload'] ?? null)) {
        /** @var array{isLive: bool, videoId: ?string, watchUrl: ?string, title: ?string} $payload */
        $payload = $cached['payload'];
        return $payload + ['cached' => true];
      }
    }

    MediaFileCache::write(self::CACHE_KEY, $result);
    return $result + ['cached' => false];
  }

  /** @return array{isLive: bool, videoId: ?string, watchUrl: ?string, title: ?string} */
  private static function fetchLive(): array
  {
    $channelId = Config::youtubeChannelId();
    // Prefer stable channel-id URL; handle can 404 after renames (@XeREDcistas → @RedXerecista).
    $candidates = [
      'https://www.youtube.com/channel/' . $channelId . '/live',
      Config::youtubeLiveUrl(),
      'https://www.youtube.com/@RedXerecista/live',
      'https://www.youtube.com/embed/live_stream?channel=' . $channelId,
    ];

    foreach ($candidates as $url) {
      try {
        $html = YouTubeHtml::fetch($url);
        if (!YouTubeHtml::livePageImpliesLive($html, $url)) {
          continue;
        }
        $videoId = YouTubeHtml::extractVideoIdFromWatchPage($html);
        if ($videoId === null || $videoId === '') {
          continue;
        }
        return [
          'isLive' => true,
          'videoId' => $videoId,
          'watchUrl' => 'https://www.youtube.com/watch?v=' . $videoId,
          'title' => YouTubeHtml::extractTitle($html),
        ];
      } catch (\Throwable) {
        // Try next candidate.
      }
    }

    // VPS IPs often get consent/empty HTML from YouTube; reader gateway bypasses that.
    return self::fetchLiveViaReader($candidates);
  }

  /**
   * @param list<string> $candidates
   * @return array{isLive: bool, videoId: ?string, watchUrl: ?string, title: ?string}
   */
  private static function fetchLiveViaReader(array $candidates): array
  {
    foreach ($candidates as $url) {
      if (!preg_match('#/(live|embed/live_stream)#i', $url)) {
        continue;
      }
      try {
        $markdown = YouTubeHtml::fetchViaReader($url);
        $parsed = YouTubeHtml::parseReaderLiveMarkdown($markdown);
        if ($parsed !== null) {
          return $parsed;
        }
      } catch (\Throwable) {
        // Try next candidate.
      }
    }

    return self::offline();
  }
}
