<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Services\Media;

use RedXerecista\Sports\Scrapers\HttpClient;

/** Shared YouTube HTML helpers for live / shorts / upcoming scrapers. */
final class YouTubeHtml
{
  public static function fetch(string $url): string
  {
    return HttpClient::fetchBuffer($url, [
      'Accept' => 'text/html,application/xhtml+xml',
      'Accept-Language' => 'es-ES,es;q=0.9,en;q=0.8',
      'Referer' => 'https://www.youtube.com/',
    ]);
  }

  /**
   * Fetch via the same reader gateway used for BeSoccer (VPS IPs are often
   * consent-walled / empty against YouTube direct HTML).
   */
  public static function fetchViaReader(string $url): string
  {
    return HttpClient::fetchBeSoccerViaReader($url, 'markdown');
  }

  /**
   * Parse Jina/reader markdown from a /live page into a live status payload.
   *
   * YouTube only redirects /live → watch?v=… while the channel is actually live.
   * When offline, Final URL stays on /live or the channel home; shelf links to old
   * VODs must not count (that caused permanent false positives).
   *
   * @return array{isLive: bool, videoId: string, watchUrl: string, title: ?string}|null
   */
  public static function parseReaderLiveMarkdown(string $markdown): ?array
  {
    if ($markdown === '' || strlen($markdown) < 80) {
      return null;
    }
    if (preg_match(
      '/LIVE_STREAM_OFFLINE|offlineVideoReason|This live stream (?:has )?ended|stream is offline/i',
      $markdown,
    )) {
      return null;
    }

    // Only the reader Final URL — never arbitrary watch?v= links in the shelf.
    if (!preg_match(
      '/Final URL:\s*https?:\/\/(?:www\.)?youtube\.com\/watch\?v=([\w-]{6,})/i',
      $markdown,
      $final,
    )) {
      return null;
    }
    $videoId = $final[1];

    $title = null;
    if (preg_match('/^Title:\s*(.+)$/mi', $markdown, $titleMatch)) {
      $clean = trim($titleMatch[1]);
      $clean = trim(preg_replace('/\s*-\s*YouTube\s*$/i', '', $clean) ?? $clean);
      // Channel home titles like "Red Xerecista" alone are not a live stream.
      if ($clean !== '' && !preg_match('/^red\s*xerecista$/i', $clean)) {
        $title = $clean;
      }
    }

    return [
      'isLive' => true,
      'videoId' => $videoId,
      'watchUrl' => 'https://www.youtube.com/watch?v=' . $videoId,
      'title' => $title,
    ];
  }

  public static function extractYtInitialData(string $html): ?array
  {
    if (!preg_match('/ytInitialData\s*=\s*(\{.+?\});<\/script>/s', $html, $match)) {
      return null;
    }
    try {
      $decoded = json_decode($match[1], true, 512, JSON_THROW_ON_ERROR);
      return is_array($decoded) ? $decoded : null;
    } catch (\Throwable) {
      return null;
    }
  }

  public static function extractTitle(string $html): ?string
  {
    if (preg_match('/property="og:title"\s+content="([^"]+)"/i', $html, $og)) {
      return trim(html_entity_decode($og[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    if (preg_match('/<title>([^<]+)<\/title>/i', $html, $title)) {
      $clean = trim(html_entity_decode($title[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
      if ($clean === '' || preg_match('/^youtube$/i', $clean)) {
        return null;
      }
      return trim(preg_replace('/\s*-\s*YouTube\s*$/i', '', $clean) ?? $clean) ?: null;
    }
    return null;
  }

  public static function extractVideoIdFromWatchPage(string $html, string $finalUrlHint = ''): ?string
  {
    if ($finalUrlHint !== '' && preg_match('/[?&]v=([\w-]{6,})/', $finalUrlHint, $fromUrl) && preg_match('/\/watch/i', $finalUrlHint)) {
      return $fromUrl[1];
    }
    if (preg_match('/rel="canonical"\s+href="https:\/\/www\.youtube\.com\/watch\?v=([\w-]{6,})"/i', $html, $canonical)) {
      return $canonical[1];
    }
    if (preg_match('/property="og:url"\s+content="https:\/\/www\.youtube\.com\/watch\?v=([\w-]{6,})"/i', $html, $og)) {
      return $og[1];
    }
    return null;
  }

  public static function htmlIndicatesNotLive(string $html): bool
  {
    if (preg_match('/LIVE_STREAM_OFFLINE|offlineVideoReason|"status"\s*:\s*"LIVE_STREAM_OFFLINE"/i', $html)) {
      return true;
    }
    if (preg_match('/"liveBroadcastContent"\s*:\s*"upcoming"/i', $html)) {
      return true;
    }
    if (preg_match('/"isUpcoming"\s*:\s*true/i', $html)) {
      return true;
    }
    // Recommendations can include isLiveNow:false while the main stream is live.
    $hasLiveNow = (bool) preg_match('/"isLiveNow"\s*:\s*true/', $html);
    if (!$hasLiveNow && preg_match('/"isLiveNow"\s*:\s*false/i', $html)) {
      return true;
    }
    if (preg_match('/rel="canonical"\s+href="([^"]+)"/i', $html, $canonical)) {
      $href = $canonical[1];
      if (preg_match('/\/(channel|@)[^"\/?]+\/?$/i', $href) && !preg_match('/watch\?v=/i', $href)) {
        return true;
      }
    }
    return false;
  }

  public static function htmlIndicatesLive(string $html): bool
  {
    if (self::htmlIndicatesNotLive($html)) {
      return false;
    }
    if (preg_match('/"isLiveNow"\s*:\s*true/', $html)) {
      return true;
    }
    if (preg_match('/"liveBroadcastContent"\s*:\s*"live"/', $html)) {
      return true;
    }
    if (preg_match('/"badgeType"\s*:\s*"LIVE_NOW"/i', $html)) {
      return true;
    }
    if (preg_match('/"label"\s*:\s*"EN DIRECTO"/i', $html) || preg_match('/"label"\s*:\s*"LIVE"/i', $html)) {
      return true;
    }
    return false;
  }

  /**
   * Direct HTML live check for /live URLs. Requires explicit live markers —
   * a bare watch video id is not enough (offline channel pages still list VODs).
   */
  public static function livePageImpliesLive(string $html, string $requestedUrl): bool
  {
    if (!preg_match('#/(live|embed/live_stream)#i', $requestedUrl)) {
      return false;
    }
    if (self::htmlIndicatesNotLive($html)) {
      return false;
    }
    return self::htmlIndicatesLive($html);
  }
}
