<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Services\Media;

use RedXerecista\Sports\Cache\MediaFileCache;
use RedXerecista\Sports\Config;
use RedXerecista\Sports\Scrapers\HttpClient;

final class IvooxFeed
{
  private const CACHE_KEY = 'ivoox-feed';
  private const TTL_SECONDS = 3600;
  private const SHOW_LABEL = 'XEREZ DEPORTIVO RADIO';
  private const FALLBACK_COVER =
    'https://static-2.ivoox.com/canales/3/a/a/1/3aa18ab4fd813b51a146ae37b6e729fc_XXL.jpg';
  private const GUEST_ACCENTS = ['#0066CC', '#00D2FF', '#EDC157', '#FF3366', '#9AB2D6'];
  private const GUEST_ROLE_COLORS = ['#00D2FF', '#627B9E', '#FFDF9B', '#A5E7FF', '#9AB2D6'];

  /**
   * @return array{episodes: list<array<string, mixed>>, cached: bool}
   */
  public static function get(bool $force = false): array
  {
    $cached = MediaFileCache::read(self::CACHE_KEY);
    if (!$force && MediaFileCache::isFresh($cached, self::TTL_SECONDS) && is_array($cached['payload'] ?? null)) {
      $episodes = is_array($cached['payload']['episodes'] ?? null) ? $cached['payload']['episodes'] : [];
      return ['episodes' => array_values($episodes), 'cached' => true];
    }

    $urls = array_values(array_unique(array_filter([
      Config::ivooxFeedUrl(),
      'https://feeds.ivoox.com/feed_fg_f11690628_filtro_1.xml',
      'https://www.ivoox.com/feed_fg_f11690628_filtro_1.xml',
    ])));

    $lastError = null;
    foreach ($urls as $feedUrl) {
      try {
        $xml = HttpClient::fetchBuffer($feedUrl, [
          'Accept' => 'application/rss+xml, application/xml, text/xml, */*',
        ]);
        $episodes = self::parseRss($xml);
        MediaFileCache::write(self::CACHE_KEY, ['episodes' => $episodes]);
        return ['episodes' => $episodes, 'cached' => false];
      } catch (\Throwable $error) {
        $lastError = $error;
      }
    }

    if (is_array($cached['payload']['episodes'] ?? null) && $cached['payload']['episodes'] !== []) {
      return ['episodes' => array_values($cached['payload']['episodes']), 'cached' => true];
    }

    throw $lastError instanceof \Throwable
      ? $lastError
      : new \RuntimeException('Unable to load iVoox feed');
  }

  /** @return list<array<string, mixed>> */
  private static function parseRss(string $xml): array
  {
    $previous = libxml_use_internal_errors(true);
    $doc = simplexml_load_string($xml);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    if ($doc === false || !isset($doc->channel)) {
      throw new \RuntimeException('Invalid iVoox RSS feed');
    }

    $channelImage = self::FALLBACK_COVER;
    if (isset($doc->channel->image->url)) {
      $channelImage = trim((string) $doc->channel->image->url) ?: self::FALLBACK_COVER;
    }

    $items = [];
    foreach ($doc->channel->item as $item) {
      $items[] = $item;
    }
    $total = count($items);
    $episodes = [];
    foreach ($items as $index => $item) {
      $mapped = self::mapItem($item, $index, $total, $channelImage);
      if ($mapped !== null) {
        $episodes[] = $mapped;
      }
    }
    if ($episodes === []) {
      throw new \RuntimeException('iVoox feed empty');
    }
    return $episodes;
  }

  /** @return array<string, mixed>|null */
  private static function mapItem(\SimpleXMLElement $item, int $index, int $total, string $channelImage): ?array
  {
    $title = trim((string) $item->title);
    $description = trim((string) $item->description);
    $link = trim((string) $item->link);
    $guid = trim((string) $item->guid) ?: ($link !== '' ? $link : 'ivoox-' . $index);

    $audioUrl = '';
    if (isset($item->enclosure['url'])) {
      $audioUrl = trim((string) $item->enclosure['url']);
    }

    $itunes = $item->children('http://www.itunes.com/dtds/podcast-1.0.dtd');
    $durationRaw = isset($itunes->duration) ? trim((string) $itunes->duration) : '';
    $durationMs = self::parseDurationMs($durationRaw);
    $image = $channelImage;
    if (isset($itunes->image['href'])) {
      $href = trim((string) $itunes->image['href']);
      if ($href !== '') {
        $image = $href;
      }
    }
    $pubDate = isset($item->pubDate) ? trim((string) $item->pubDate) : '';

    if ($title === '' || $audioUrl === '') {
      return null;
    }

    $guests = self::parseGuestsFromDescription($description);
    $episodeNumber = max($total - $index, 1);
    $durationLabel = self::formatDurationLabel($durationMs, $durationRaw);

    return [
      'id' => $guid,
      'episodeNumber' => $episodeNumber,
      'badge' => 'PODCAST OFICIAL',
      'showLabel' => self::SHOW_LABEL,
      'seasonLabel' => 'Tertulia',
      'location' => 'Xerez Deportivo Radio · iVoox',
      'title' => $title,
      'description' => $description,
      'coverImage' => ['uri' => $image],
      'durationMs' => $durationMs,
      'durationLabel' => $durationLabel,
      'qualityLabel' => 'MP3',
      'audioUrl' => $audioUrl,
      'youtubeUrl' => Config::youtubeChannelUrl(),
      'downloadUrl' => $audioUrl,
      'shareUrl' => $link !== '' ? $link : $audioUrl,
      'guests' => $guests,
      'chapters' => [],
      'notes' => [
        'body' => $description,
        'hotTopics' => [],
        'commentCount' => 0,
      ],
      'categoryLabel' => 'TERTULIA',
      'metaLabel' => self::formatRelativeDate($pubDate) . ' · ' . $durationLabel,
    ];
  }

  /** @return list<array<string, mixed>> */
  private static function parseGuestsFromDescription(string $description): array
  {
    if (!preg_match('/hoy con\s+(.+?)(?:\.|$)/iu', $description, $match)) {
      return [];
    }
    $raw = preg_replace('/\s+y\s+/iu', ', ', $match[1]) ?? $match[1];
    $parts = array_values(array_filter(array_map('trim', explode(',', $raw))));
    $guests = [];
    foreach (array_slice($parts, 0, 5) as $index => $entry) {
      $role = 'Invitado';
      if (preg_match('/\(([^)]+)\)/u', $entry, $roleMatch)) {
        $role = trim($roleMatch[1]);
      }
      $name = trim(preg_replace('/\([^)]*\)/u', '', $entry) ?? $entry);
      if ($name === '') {
        continue;
      }
      $guests[] = [
        'id' => 'guest-' . ($index + 1) . '-' . preg_replace('/\s+/', '-', mb_strtolower($name)),
        'name' => $name,
        'role' => $role,
        'avatar' => ['uri' => self::FALLBACK_COVER],
        'accentColor' => self::GUEST_ACCENTS[$index % count(self::GUEST_ACCENTS)],
        'roleColor' => self::GUEST_ROLE_COLORS[$index % count(self::GUEST_ROLE_COLORS)],
      ];
    }
    return $guests;
  }

  private static function parseDurationMs(string $value): int
  {
    $parts = array_map('intval', array_filter(explode(':', $value), static fn ($p) => $p !== ''));
    if (count($parts) === 3) {
      return (($parts[0] * 60 + $parts[1]) * 60 + $parts[2]) * 1000;
    }
    if (count($parts) === 2) {
      return ($parts[0] * 60 + $parts[1]) * 1000;
    }
    if (count($parts) === 1) {
      return $parts[0] * 1000;
    }
    return 0;
  }

  private static function formatDurationLabel(int $ms, string $fallback): string
  {
    if (str_contains($fallback, ':')) {
      return $fallback;
    }
    if ($ms <= 0) {
      return '0:00';
    }
    $totalSeconds = (int) floor($ms / 1000);
    $hours = (int) floor($totalSeconds / 3600);
    $minutes = (int) floor(($totalSeconds % 3600) / 60);
    $seconds = $totalSeconds % 60;
    if ($hours > 0) {
      return $hours . ':' . str_pad((string) $minutes, 2, '0', STR_PAD_LEFT) . ':' . str_pad((string) $seconds, 2, '0', STR_PAD_LEFT);
    }
    return $minutes . ':' . str_pad((string) $seconds, 2, '0', STR_PAD_LEFT);
  }

  private static function formatRelativeDate(string $pubDate): string
  {
    $ts = strtotime($pubDate);
    if ($ts === false) {
      return 'Tertulia oficial';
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
}
