<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Services\Media;

use RedXerecista\Sports\Cache\MediaFileCache;
use RedXerecista\Sports\Config;
use RedXerecista\Sports\Scrapers\HttpClient;

final class YouTubeAtomFeed
{
  private const TTL_SECONDS = 3600;

  /**
   * @return array{videos: list<array<string, mixed>>, channel: string, cached: bool}
   */
  public static function get(string $channel, bool $force = false): array
  {
    $channel = strtolower(trim($channel));
    if ($channel !== 'rx' && $channel !== 'club') {
      throw new \InvalidArgumentException('channel must be rx or club');
    }

    $cacheKey = 'youtube-feed-' . $channel;
    $cached = MediaFileCache::read($cacheKey);
    if (!$force && MediaFileCache::isFresh($cached, self::TTL_SECONDS) && is_array($cached['payload'] ?? null)) {
      $videos = is_array($cached['payload']['videos'] ?? null) ? $cached['payload']['videos'] : [];
      return ['videos' => array_values($videos), 'channel' => $channel, 'cached' => true];
    }

    $feedUrl = $channel === 'club'
      ? Config::clubYoutubeFeedUrl()
      : Config::youtubeFeedUrl();

    try {
      $xml = HttpClient::fetchBuffer($feedUrl, [
        'Accept' => 'application/atom+xml, application/xml, text/xml, */*',
      ]);
      $videos = self::parseAtom($xml);
      MediaFileCache::write($cacheKey, ['videos' => $videos, 'channel' => $channel]);
      return ['videos' => $videos, 'channel' => $channel, 'cached' => false];
    } catch (\Throwable $error) {
      if (is_array($cached['payload']['videos'] ?? null) && $cached['payload']['videos'] !== []) {
        return [
          'videos' => array_values($cached['payload']['videos']),
          'channel' => $channel,
          'cached' => true,
        ];
      }
      throw $error;
    }
  }

  /** @return list<array<string, mixed>> */
  private static function parseAtom(string $xml): array
  {
    $previous = libxml_use_internal_errors(true);
    $doc = simplexml_load_string($xml);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($doc === false) {
      throw new \RuntimeException('Invalid YouTube Atom feed');
    }

    $doc->registerXPathNamespace('atom', 'http://www.w3.org/2005/Atom');
    $doc->registerXPathNamespace('yt', 'http://www.youtube.com/xml/schemas/2015');
    $doc->registerXPathNamespace('media', 'http://search.yahoo.com/mrss/');

    $entries = $doc->xpath('//atom:entry') ?: [];
    $videos = [];
    foreach ($entries as $entry) {
      $entry->registerXPathNamespace('yt', 'http://www.youtube.com/xml/schemas/2015');
      $entry->registerXPathNamespace('media', 'http://search.yahoo.com/mrss/');
      $entry->registerXPathNamespace('atom', 'http://www.w3.org/2005/Atom');

      $videoIdNodes = $entry->xpath('./yt:videoId');
      $videoId = $videoIdNodes && isset($videoIdNodes[0]) ? trim((string) $videoIdNodes[0]) : '';
      if ($videoId === '') {
        $id = trim((string) ($entry->children('http://www.w3.org/2005/Atom')->id ?? ''));
        $videoId = preg_replace('/^yt:video:/', '', $id) ?? '';
      }
      $title = trim((string) ($entry->children('http://www.w3.org/2005/Atom')->title ?? ''));
      $published = trim((string) ($entry->children('http://www.w3.org/2005/Atom')->published ?? ''));
      if ($published === '') {
        $published = trim((string) ($entry->children('http://www.w3.org/2005/Atom')->updated ?? ''));
      }

      $thumb = '';
      $thumbNodes = $entry->xpath('.//media:thumbnail');
      if ($thumbNodes && isset($thumbNodes[0]['url'])) {
        $thumb = (string) $thumbNodes[0]['url'];
      }
      if ($thumb === '' && $videoId !== '') {
        $thumb = 'https://i.ytimg.com/vi/' . $videoId . '/hqdefault.jpg';
      }

      $description = '';
      $descNodes = $entry->xpath('.//media:description');
      if ($descNodes && isset($descNodes[0])) {
        $description = trim((string) $descNodes[0]);
      }

      $views = null;
      $statNodes = $entry->xpath('.//media:statistics');
      if ($statNodes && isset($statNodes[0]['views'])) {
        $viewsRaw = (int) $statNodes[0]['views'];
        $views = $viewsRaw >= 0 ? $viewsRaw : null;
      }

      $url = '';
      foreach ($entry->children('http://www.w3.org/2005/Atom')->link as $link) {
        $rel = (string) ($link['rel'] ?? '');
        $href = (string) ($link['href'] ?? '');
        if ($href !== '' && ($rel === 'alternate' || $rel === '')) {
          $url = $href;
          if ($rel === 'alternate') {
            break;
          }
        }
      }
      if ($url === '' && $videoId !== '') {
        $url = 'https://www.youtube.com/watch?v=' . $videoId;
      }

      if ($videoId === '' || $title === '') {
        continue;
      }

      $videos[] = [
        'id' => 'yt-' . $videoId,
        'videoId' => $videoId,
        'title' => $title,
        'description' => $description,
        'publishedAt' => $published,
        'thumbnail' => ['uri' => $thumb],
        'url' => $url,
        'viewCount' => $views,
        'metaLabel' => self::metaLabel($published, $views),
      ];
    }

    if ($videos === []) {
      throw new \RuntimeException('YouTube Atom feed empty');
    }

    return $videos;
  }

  private static function metaLabel(string $publishedAt, ?int $views): string
  {
    return self::formatRelativeDate($publishedAt) . ' · ' . self::formatViews($views);
  }

  private static function formatRelativeDate(string $publishedAt): string
  {
    $ts = strtotime($publishedAt);
    if ($ts === false) {
      return 'YouTube';
    }
    $diff = time() - $ts;
    $day = 86400;
    if ($diff < $day) {
      return 'Hoy';
    }
    if ($diff < 2 * $day) {
      return 'Ayer';
    }
    if ($diff < 7 * $day) {
      return 'Hace ' . (int) floor($diff / $day) . ' días';
    }
    if ($diff < 30 * $day) {
      $weeks = (int) floor($diff / (7 * $day));
      return $weeks === 1 ? 'Hace 1 semana' : 'Hace ' . $weeks . ' semanas';
    }
    return date('j M Y', $ts);
  }

  private static function formatViews(?int $views): string
  {
    if ($views === null) {
      return 'YouTube';
    }
    if ($views >= 1000) {
      $compact = $views / 1000;
      $label = $compact >= 10 ? (string) (int) round($compact) . 'k' : number_format($compact, 1) . 'k';
      return $label . ' vistas';
    }
    return $views . ' vistas';
  }
}
