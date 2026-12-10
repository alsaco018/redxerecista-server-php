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

    $videoId = null;
    if (preg_match(
      '/Final URL:\s*https?:\/\/(?:www\.)?youtube\.com\/watch\?v=([\w-]{6,})/i',
      $markdown,
      $final,
    )) {
      $videoId = $final[1];
    } elseif (preg_match('/https?:\/\/(?:www\.)?youtube\.com\/watch\?v=([\w-]{6,})/i', $markdown, $any)) {
      $videoId = $any[1];
    }

    if ($videoId === null || $videoId === '') {
      return null;
    }

    $looksLive = (bool) preg_match('/\bwatching now\b/i', $markdown)
      || (bool) preg_match('/\b\d[\d.,]*\s+watching\b/i', $markdown)
      || (bool) preg_match('/(?m)^Live\b/', $markdown)
      || (bool) preg_match('/\bEN DIRECTO\b/i', $markdown);

    // /live that resolved to watch?v=… without offline markers is live.
    if (!$looksLive && preg_match('/URL Source:.*\/live/i', $markdown)) {
      $looksLive = true;
    }
    if (!$looksLive && preg_match(
      '/Final URL:\s*https?:\/\/(?:www\.)?youtube\.com\/watch\?v=/i',
      $markdown,
    )) {
      $looksLive = true;
    }

    if (!$looksLive) {
      return null;
    }

    $title = null;
    if (preg_match('/^Title:\s*(.+)$/mi', $markdown, $titleMatch)) {
      $clean = trim($titleMatch[1]);
      $clean = trim(preg_replace('/\s*-\s*YouTube\s*$/i', '', $clean) ?? $clean);
      $title = $clean !== '' ? $clean : null;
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
   * When fetching a /live URL, YouTube often lands on watch?v=… without always
   * embedding isLiveNow:true in the first HTML payload. A watch video id plus
   * no offline markers is enough to treat the channel as live.
   */
  public static function livePageImpliesLive(string $html, string $requestedUrl): bool
  {
    if (!preg_match('#/(live|embed/live_stream)#i', $requestedUrl)) {
      return false;
    }
    if (self::htmlIndicatesNotLive($html)) {
      return false;
    }
    if (self::htmlIndicatesLive($html)) {
      return true;
    }
    $videoId = self::extractVideoIdFromWatchPage($html);
    return $videoId !== null && $videoId !== '';
  }
}
