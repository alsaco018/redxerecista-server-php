<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Scrapers;

use RedXerecista\Sports\Config;
use RedXerecista\Sports\Utils\Teams;

final class LaPreferente
{
  private const SITE_ORIGIN = 'https://www.lapreferente.com';

  private static function toAbsoluteUrl(string $value): string
  {
    if (str_starts_with($value, 'http')) {
      return $value;
    }
    return self::SITE_ORIGIN . '/' . ltrim($value, '/');
  }

  private static function extensionFromUrl(string $url): string
  {
    $clean = explode('?', $url, 2)[0];
    $ext = strtolower(pathinfo($clean, PATHINFO_EXTENSION));
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)) {
      return '.' . $ext;
    }
    return '.png';
  }

  /**
   * @return array{localPath: string, contentHash: string, publicUrl: string, changed: bool}
   */
  private static function downloadAssetIfChanged(
    string $sourceUrl,
    string $targetDir,
    string $fileBase,
    ?string $existingHash = null,
  ): array {
    $host = strtolower((string) (parse_url($sourceUrl, PHP_URL_HOST) ?? ''));
    $buffer = str_contains($host, 'lapreferente.com')
      ? HttpClient::fetchLaPreferenteBuffer($sourceUrl)
      : HttpClient::fetchBuffer($sourceUrl);
    $hash = Teams::contentHash($buffer);
    $ext = self::extensionFromUrl($sourceUrl);
    $fileName = $fileBase . $ext;
    $localPath = $targetDir . '/' . $fileName;
    $kind = basename($targetDir);
    $publicUrl = Config::publicBaseUrl() . '/assets/' . $kind . '/' . $fileName;

    if ($existingHash !== null && $existingHash === $hash && is_file($localPath)) {
      return [
        'localPath' => $localPath,
        'contentHash' => $hash,
        'publicUrl' => $publicUrl,
        'changed' => false,
      ];
    }

    if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
      throw new \RuntimeException('Unable to create asset directory: ' . $targetDir);
    }
    if (file_put_contents($localPath, $buffer) === false) {
      throw new \RuntimeException('Unable to write asset: ' . $localPath);
    }

    return [
      'localPath' => $localPath,
      'contentHash' => $hash,
      'publicUrl' => $publicUrl,
      'changed' => true,
    ];
  }

  /**
   * @return list<array{id: string, name: string, sourceUrl: string}>
   */
  private static function parseBadges(string $html): array
  {
    $start = strpos($html, 'id="filaEscudos"');
    if ($start === false) {
      return [];
    }
    $chunk = substr($html, $start, 20000);
    $badges = [];
    $seen = [];

    if (preg_match_all(
      '/<img title="([^"]+)" id="escudo(\d+)"[^>]*src="([^"]+)"/i',
      $chunk,
      $matches,
      PREG_SET_ORDER,
    ) === false) {
      return [];
    }

    foreach ($matches as $match) {
      $name = Teams::decodeHtmlEntities(trim($match[1]));
      $sourceId = $match[2];
      $sourceUrl = self::toAbsoluteUrl($match[3]);
      $id = Teams::stableTeamId($name);
      if (isset($seen[$id])) {
        continue;
      }
      $seen[$id] = true;
      $badges[] = [
        'id' => $id !== '' ? $id : ('lpf-' . $sourceId),
        'name' => $name,
        'sourceUrl' => $sourceUrl,
      ];
    }

    return $badges;
  }

  /**
   * @return list<array<string, mixed>>
   */
  private static function parseFeaturedPlayers(string $html): array
  {
    $start = strpos($html, 'id="jugadoresDestacadosEquipo"');
    if ($start === false) {
      return [];
    }
    $end = strpos($html, 'id="competicionesActivasEquipo"', $start);
    $chunk = substr($html, $start, $end !== false && $end > $start ? $end - $start : 12000);
    $players = [];

    if (preg_match_all('/<tr bgcolor="#EFEFEF">([\s\S]*?)<\/tr>/i', $chunk, $rowMatches) === false) {
      return [];
    }

    foreach ($rowMatches[1] as $row) {
      $role = null;
      if (preg_match('/title="([^"]+)"/i', $row, $roleMatch)) {
        $role = $roleMatch[1];
      }
      if (!preg_match('/<a href="([^"]+)">([^<]+)<\/a>/i', $row, $link)) {
        continue;
      }
      $photo = null;
      if (preg_match('/src="(imagenes\/jugadores\/[^"]+)"/i', $row, $photoMatch)) {
        $photo = $photoMatch[1];
      }
      $statsLabel = null;
      if (preg_match('/font-style:italic[^>]*>\s*([^<]+)\s*</i', $row, $statsMatch)) {
        $statsLabel = trim($statsMatch[1]);
      }

      $name = Teams::decodeHtmlEntities(trim($link[2]));
      $href = $link[1];
      $id = preg_match('/J(\d+)/i', $href, $idMatch)
        ? 'player-' . $idMatch[1]
        : 'player-' . Teams::stableTeamId($name);

      $players[] = [
        'id' => $id,
        'name' => $name,
        'roleLabel' => $role !== null ? Teams::decodeHtmlEntities($role) : null,
        'position' => null,
        'photoUrl' => $photo !== null ? self::toAbsoluteUrl($photo) : null,
        'photoPath' => null,
        'statsLabel' => $statsLabel !== null ? Teams::decodeHtmlEntities($statsLabel) : null,
        'sourceUrl' => self::toAbsoluteUrl($href),
      ];
    }

    return $players;
  }

  /**
   * @param list<array<string, mixed>> $players
   * @return array{name: string, goals: int}|null
   */
  private static function parsePichichiFromFeatured(array $players): ?array
  {
    foreach ($players as $player) {
      $haystack = ($player['roleLabel'] ?? '') . ' ' . ($player['statsLabel'] ?? '');
      if (!preg_match('/goleador|goles/i', $haystack)) {
        continue;
      }
      $statsLabel = (string) ($player['statsLabel'] ?? '');
      if ($statsLabel === '' || !preg_match('/(\d+)\s*Goles?/i', $statsLabel, $goalsMatch)) {
        return null;
      }
      return [
        'name' => (string) $player['name'],
        'goals' => (int) $goalsMatch[1],
      ];
    }
    return null;
  }

  /**
   * @param list<array<string, mixed>> $existingBadges
   * @return array{
   *   badges: list<array<string, mixed>>,
   *   featuredPlayers: list<array<string, mixed>>,
   *   pichichi: array{name: string, goals: int}|null,
   *   sourceAvailable: bool,
   *   structureValid: bool
   * }
   */
  public static function scrapeExtras(array $existingBadges = []): array
  {
    try {
      $html = HttpClient::fetchLaPreferenteHtml(Config::xerez()['laPreferenteTeamUrl']);
    } catch (\Throwable) {
      return [
        'badges' => $existingBadges,
        'featuredPlayers' => [],
        'pichichi' => null,
        'sourceAvailable' => false,
        'structureValid' => false,
      ];
    }

    $hasBadges = str_contains($html, 'id="filaEscudos"');
    $hasPlayers = str_contains($html, 'id="jugadoresDestacadosEquipo"');
    $structureValid = $hasBadges && $hasPlayers;

    if (!$structureValid) {
      return [
        'badges' => $existingBadges,
        'featuredPlayers' => [],
        'pichichi' => null,
        'sourceAvailable' => true,
        'structureValid' => false,
      ];
    }

    $existingById = [];
    foreach ($existingBadges as $badge) {
      $existingById[(string) $badge['id']] = $badge;
    }

    $parsedBadges = self::parseBadges($html);
    $badges = [];
    foreach ($parsedBadges as $badge) {
      $previous = $existingById[$badge['id']] ?? null;
      try {
        $stored = self::downloadAssetIfChanged(
          $badge['sourceUrl'],
          Config::badgesDir(),
          $badge['id'],
          isset($previous['contentHash']) ? (string) $previous['contentHash'] : null,
        );
        $badges[] = [
          'id' => $badge['id'],
          'name' => $badge['name'],
          'displayName' => Teams::displayTeamName($badge['name']),
          'sourceUrl' => $badge['sourceUrl'],
          'localPath' => $stored['localPath'],
          'publicUrl' => $stored['publicUrl'],
          'contentHash' => $stored['contentHash'],
          'updatedAt' => gmdate('Y-m-d\TH:i:s.000\Z'),
        ];
      } catch (\Throwable) {
        if ($previous !== null) {
          $badges[] = $previous;
        }
      }
    }

    foreach ($existingBadges as $previous) {
      $found = false;
      foreach ($badges as $badge) {
        if ($badge['id'] === $previous['id']) {
          $found = true;
          break;
        }
      }
      if (!$found) {
        $badges[] = $previous;
      }
    }

    $featuredPlayers = self::parseFeaturedPlayers($html);
    foreach ($featuredPlayers as &$player) {
      if (empty($player['photoUrl'])) {
        continue;
      }
      try {
        $stored = self::downloadAssetIfChanged(
          (string) $player['photoUrl'],
          Config::playersDir(),
          (string) $player['id'],
        );
        $player['photoPath'] = $stored['localPath'];
        $player['photoUrl'] = $stored['publicUrl'];
      } catch (\Throwable) {
        // Keep remote URL as last resort.
      }
    }
    unset($player);

    return [
      'badges' => $badges,
      'featuredPlayers' => $featuredPlayers,
      'pichichi' => self::parsePichichiFromFeatured($featuredPlayers),
      'sourceAvailable' => true,
      'structureValid' => true,
    ];
  }

  /**
   * @param list<array<string, mixed>> $badges
   * @return array<string, string|null>
   */
  public static function crestMapFromBadges(array $badges): array
  {
    $map = [];
    foreach ($badges as $badge) {
      $url = isset($badge['publicUrl']) ? (string) $badge['publicUrl'] : null;
      $map[(string) $badge['id']] = $url;
      $map[Teams::normalizeTeamKey((string) $badge['name'])] = $url;
      if (isset($badge['displayName'])) {
        $map[Teams::normalizeTeamKey((string) $badge['displayName'])] = $url;
      }
    }
    return $map;
  }
}
