<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Services\Media;

use RedXerecista\Sports\Cache\MediaFileCache;
use RedXerecista\Sports\Config;

final class YouTubeUpcoming
{
  private const CACHE_KEY = 'youtube-upcoming';
  private const TTL_SECONDS = 43200; // 12h
  private const POST_AIR_GRACE_SECONDS = 7200; // 2h

  /**
   * @return array{emission: ?array<string, mixed>, cached: bool}
   */
  public static function get(bool $force = false): array
  {
    $cached = MediaFileCache::read(self::CACHE_KEY);
    if (!$force && MediaFileCache::isFresh($cached, self::TTL_SECONDS) && is_array($cached['payload'] ?? null)) {
      $emission = $cached['payload']['emission'] ?? null;
      if (is_array($emission) && self::isEmissionVisible((string) ($emission['airAt'] ?? ''))) {
        return ['emission' => $emission, 'cached' => true];
      }
      if ($emission === null) {
        return ['emission' => null, 'cached' => true];
      }
    }

    $emission = null;
    try {
      $emission = self::fetchViaStreamsPages();
    } catch (\Throwable) {
      $emission = null;
    }

    if ($emission === null && is_array($cached['payload']['emission'] ?? null)) {
      $stale = $cached['payload']['emission'];
      if (self::isEmissionVisible((string) ($stale['airAt'] ?? ''))) {
        return ['emission' => $stale, 'cached' => true];
      }
    }

    if ($emission !== null && !self::isEmissionVisible((string) ($emission['airAt'] ?? ''))) {
      $emission = null;
    }

    MediaFileCache::write(self::CACHE_KEY, ['emission' => $emission]);
    return ['emission' => $emission, 'cached' => false];
  }

  private static function isEmissionVisible(string $airAtIso): bool
  {
    $airMs = strtotime($airAtIso);
    if ($airMs === false) {
      return false;
    }
    return ($airMs + self::POST_AIR_GRACE_SECONDS) >= time();
  }

  /** @return array<string, mixed>|null */
  private static function fetchViaStreamsPages(): ?array
  {
    $candidates = [
      Config::youtubeStreamsUrl(),
      'https://www.youtube.com/channel/' . Config::youtubeChannelId() . '/streams',
      'https://www.youtube.com/@RedXerecista/streams',
    ];

    foreach (array_values(array_unique($candidates)) as $streamsUrl) {
      try {
        $streamsHtml = YouTubeHtml::fetch($streamsUrl);
        $videoId = self::extractUpcomingVideoId($streamsHtml);
        if ($videoId === null) {
          continue;
        }
        $watchHtml = YouTubeHtml::fetch('https://www.youtube.com/watch?v=' . $videoId);
        $scheduled = self::extractScheduledStart($watchHtml);
        if ($scheduled === null || !self::isEmissionVisible($scheduled['airAt'])) {
          continue;
        }
        return [
          'airAt' => $scheduled['airAt'],
          'videoId' => $videoId,
          'title' => $scheduled['title'],
          'watchUrl' => 'https://www.youtube.com/watch?v=' . $videoId,
          'fetchedAt' => (int) round(microtime(true) * 1000),
        ];
      } catch (\Throwable) {
        // Try next.
      }
    }

    return null;
  }

  public static function extractUpcomingVideoId(string $html): ?string
  {
    $initial = $html;
    if (preg_match('/ytInitialData\s*=\s*(\{[\s\S]*?\});\s*<\/script>/', $html, $m)) {
      $initial = $m[1];
    }

    $patterns = [
      '/"text"\s*:\s*"Próximamente"[\s\S]{0,500}?"animationActivationTargetId"\s*:\s*"([\w-]{11})"/u',
      '/"animationActivationTargetId"\s*:\s*"([\w-]{11})"[\s\S]{0,500}?"text"\s*:\s*"Próximamente"/u',
      '/"text"\s*:\s*"Upcoming"[\s\S]{0,500}?"animationActivationTargetId"\s*:\s*"([\w-]{11})"/',
      '/"animationActivationTargetId"\s*:\s*"([\w-]{11})"[\s\S]{0,500}?"text"\s*:\s*"Upcoming"/',
    ];
    foreach ($patterns as $pattern) {
      if (preg_match($pattern, $initial, $match)) {
        return $match[1];
      }
    }

    if (preg_match('/"content"\s*:\s*"Programado[^"]*"/i', $initial, $prog, PREG_OFFSET_CAPTURE)) {
      $idx = (int) $prog[0][1];
      $window = substr($initial, max(0, $idx - 3500), 3700);
      if (preg_match('/\/vi\/([\w-]{11})\//', $window, $fromVi)) {
        return $fromVi[1];
      }
      if (preg_match('/"addedVideoId"\s*:\s*"([\w-]{11})"/', $window, $fromAdded)) {
        return $fromAdded[1];
      }
    }

    return null;
  }

  /** @return array{airAt: string, title: ?string}|null */
  public static function extractScheduledStart(string $html): ?array
  {
    $startTimestamp = null;
    if (preg_match('/"startTimestamp"\s*:\s*"([^"]+)"/', $html, $m)) {
      $startTimestamp = $m[1];
    }
    $scheduledUnix = null;
    if (preg_match('/"scheduledStartTime"\s*:\s*"(\d+)"/', $html, $m)) {
      $scheduledUnix = $m[1];
    }

    $airAt = $startTimestamp;
    if ($airAt === null && $scheduledUnix !== null) {
      $airAt = gmdate('Y-m-d\TH:i:s.000\Z', (int) $scheduledUnix);
    }
    if ($airAt === null) {
      return null;
    }

    $airMs = strtotime($airAt);
    if ($airMs === false) {
      return null;
    }

    $isUpcoming =
      preg_match('/"isUpcoming"\s*:\s*true/i', $html)
      || preg_match('/"isLiveNow"\s*:\s*false/i', $html)
      || $startTimestamp !== null
      || $scheduledUnix !== null;

    if (!$isUpcoming && ($airMs + self::POST_AIR_GRACE_SECONDS) < time()) {
      return null;
    }

    return [
      'airAt' => gmdate('Y-m-d\TH:i:s.000\Z', $airMs),
      'title' => YouTubeHtml::extractTitle($html),
    ];
  }
}
