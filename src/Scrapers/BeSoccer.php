<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Scrapers;

use RedXerecista\Sports\Config;
use RedXerecista\Sports\Utils\Teams;

/**
 * Xerez DFC squad / highlights from BeSoccer plantilla page.
 */
final class BeSoccer
{
  private const SITE_ORIGIN = 'https://es.besoccer.com';

  /**
   * @return array{
   *   featuredPlayers: list<array<string, mixed>>,
   *   pichichi: array{name: string, goals: int}|null,
   *   sourceAvailable: bool
   * }
   */
  public static function scrapeSquadExtras(): array
  {
    $empty = [
      'featuredPlayers' => [],
      'pichichi' => null,
      'sourceAvailable' => false,
    ];

    $featuredPlayers = [];
    $pichichi = null;
    $errors = [];

    // 1) Direct HTML (works on residential IPs / with proxy).
    try {
      $html = HttpClient::fetchBeSoccerHtml(Config::beSoccerSquadUrl());
      $featuredPlayers = self::parseFeaturedPlayers($html);
      $pichichi = self::pichichiFromFeatured($featuredPlayers)
        ?? self::parsePichichiFromSquadTable($html);
    } catch (\Throwable $error) {
      $errors[] = 'direct: ' . $error->getMessage();
    }

    // 2) Plantilla via reader gateway (bypasses Fastly 403; smaller payload).
    if ($featuredPlayers === []) {
      try {
        $raw = HttpClient::fetchBeSoccerViaReader(Config::beSoccerSquadUrl(), 'markdown');
        $featuredPlayers = self::parseFeaturedFromMarkdown($raw);
        $pichichi = self::pichichiFromFeatured($featuredPlayers)
          ?? self::parsePichichiFromMarkdownSquad($raw);
      } catch (\Throwable $error) {
        $errors[] = 'page-reader: ' . $error->getMessage();
      }
    }

    // 3) Ajax JSON via reader if the plantilla markdown path failed.
    if ($featuredPlayers === []) {
      try {
        $raw = HttpClient::fetchBeSoccerViaReader(Config::beSoccerAjaxSquadUrl(), 'text');
        $featuredPlayers = self::parseFeaturedFromAjaxPayload($raw);
        $pichichi = self::pichichiFromFeatured($featuredPlayers);
      } catch (\Throwable $error) {
        $errors[] = 'ajax-reader: ' . $error->getMessage();
      }
    }

    if ($featuredPlayers === [] && $pichichi === null) {
      error_log('[besoccer] squad fetch failed: ' . implode(' | ', $errors));
      return $empty;
    }

    foreach ($featuredPlayers as $index => $player) {
      $photoUrl = is_string($player['photoUrl'] ?? null) ? (string) $player['photoUrl'] : '';
      if ($photoUrl === '') {
        continue;
      }
      try {
        $stored = self::downloadAssetIfChanged(
          $photoUrl,
          Config::playersDir(),
          (string) $player['id'],
        );
        $featuredPlayers[$index]['photoPath'] = $stored['localPath'];
        $featuredPlayers[$index]['photoUrl'] = $stored['publicUrl'];
      } catch (\Throwable) {
        // Keep remote CDN URL.
      }
    }

    return [
      'featuredPlayers' => $featuredPlayers,
      'pichichi' => $pichichi,
      'sourceAvailable' => $featuredPlayers !== [] || $pichichi !== null,
    ];
  }

  /**
   * @return list<array<string, mixed>>
   */
  public static function parseFeaturedFromAjaxPayload(string $raw): array
  {
    if (!preg_match(
      '/"players_featured_performance"\s*:\s*(\[.*?\])\s*,\s*"players_featured_physical"/s',
      $raw,
      $match,
    )) {
      return [];
    }

    $decoded = json_decode($match[1], true);
    if (!is_array($decoded)) {
      return [];
    }

    $players = [];
    foreach ($decoded as $item) {
      if (!is_array($item)) {
        continue;
      }
      $name = trim((string) ($item['player_name'] ?? ''));
      $roleLabel = trim((string) ($item['name'] ?? ''));
      if ($name === '' || $roleLabel === '') {
        continue;
      }
      $value = trim((string) ($item['value'] ?? ''));
      $alias = trim((string) ($item['player_alias'] ?? ''));
      $id = trim((string) ($item['id'] ?? ''));
      $photoUrl = trim((string) ($item['player_avatar'] ?? ''));
      $sourceUrl = $alias !== ''
        ? self::toAbsoluteUrl('/jugador/' . ltrim($alias, '/'))
        : null;

      $players[] = [
        'id' => $id !== '' ? 'player-besoccer-' . $id : self::playerIdFromUrl($sourceUrl ?? $name, $name, $photoUrl),
        'name' => $name,
        'roleLabel' => $roleLabel,
        'position' => null,
        'photoUrl' => $photoUrl !== '' ? self::toAbsoluteUrl($photoUrl) : null,
        'photoPath' => null,
        'statsLabel' => self::formatStatsLabel($roleLabel, $value),
        'sourceUrl' => $sourceUrl,
      ];
    }

    return $players;
  }

  /**
   * @return list<array<string, mixed>>
   */
  public static function parseFeaturedFromMarkdown(string $markdown): array
  {
    if (!preg_match(
      '/##\s*Jugadores destacados\s*\n+\\|([^\n]+)\\|\s*\n\\|[-| :]+\\|\s*\n\\|([^\n]+)\\|/u',
      $markdown,
      $match,
    )) {
      return [];
    }

    $roles = array_values(array_filter(array_map(
      static fn(string $part): string => trim($part),
      explode('|', $match[1]),
    )));
    $cells = array_values(array_filter(array_map(
      static fn(string $part): string => trim($part),
      explode('|', $match[2]),
    )));

    $players = [];
    foreach ($cells as $index => $cell) {
      $roleLabel = $roles[$index] ?? null;
      if ($roleLabel === null || $cell === '') {
        continue;
      }
      if (!preg_match(
        '/\[(?:!\[.*?\]\(([^)]+)\)\s*)?(.+?)\]\((https?:\/\/[^)]+)\)/u',
        $cell,
        $cellMatch,
      )) {
        continue;
      }
      $photoUrl = isset($cellMatch[1]) && $cellMatch[1] !== ''
        ? self::toAbsoluteUrl($cellMatch[1])
        : null;
      $sourceUrl = self::toAbsoluteUrl($cellMatch[3]);
      $label = trim(preg_replace('/\s+/', ' ', $cellMatch[2]) ?? '');
      // "Joaquín Bachuri 7" / "Alex Kinateder 1339'"
      $statRaw = null;
      $name = $label;
      if (preg_match('/^(.*?)(\d+\'?)\s*$/u', $label, $split)) {
        $name = trim($split[1]);
        $statRaw = $split[2];
      }
      if ($name === '') {
        continue;
      }

      $players[] = [
        'id' => self::playerIdFromUrl($sourceUrl, $name, $photoUrl),
        'name' => $name,
        'roleLabel' => $roleLabel,
        'position' => null,
        'photoUrl' => $photoUrl,
        'photoPath' => null,
        'statsLabel' => self::formatStatsLabel($roleLabel, $statRaw),
        'sourceUrl' => $sourceUrl,
      ];
    }

    return $players;
  }

  /**
   * @return array{name: string, goals: int}|null
   */
  public static function parsePichichiFromMarkdownSquad(string $markdown): ?array
  {
    $best = null;
    foreach (preg_split('/\n/', $markdown) ?: [] as $line) {
      if (!str_contains($line, 'besoccer.com/jugador/')) {
        continue;
      }
      if (!preg_match('/\|\s*\d+\s*\|.*?\|\s*\[([^\]]+)\]\(https?:\/\/es\.besoccer\.com\/jugador\/[^)]+\)\s*\|(?:[^|]*\|){3}\s*(\d+)\s*\|/u', $line, $m)) {
        // Broader: name link then later goals column near end of performance block.
        if (!preg_match('/\[([^\]]+)\]\(https?:\/\/es\.besoccer\.com\/jugador\/[^)]+\).*?\|\s*(\d+)\s*\|\s*\d+\s*\|\s*\d+\s*\|/u', $line, $m)) {
          continue;
        }
      }
      $name = trim($m[1]);
      $goals = (int) $m[2];
      // Skip keeper-like rows where "goals" are actually goals conceded in some layouts.
      if ($name === '' || $goals <= 0) {
        continue;
      }
      if ($best === null || $goals > $best['goals']) {
        $best = ['name' => $name, 'goals' => $goals];
      }
    }
    return $best;
  }

  /**
   * @return list<array{
   *   id: string,
   *   name: string,
   *   roleLabel: string|null,
   *   position: null,
   *   photoUrl: string|null,
   *   photoPath: null,
   *   statsLabel: string|null,
   *   sourceUrl: string|null
   * }>
   */
  public static function parseFeaturedPlayers(string $html): array
  {
    if (!preg_match(
      '/Jugadores\s+destacados[\s\S]*?<table[^>]*>([\s\S]*?)<\/table>/i',
      $html,
      $tableMatch,
    )) {
      return [];
    }

    $tableHtml = $tableMatch[1];
    if (!preg_match('/<tr[^>]*class="[^"]*row-head[^"]*"[^>]*>([\s\S]*?)<\/tr>/i', $tableHtml, $headMatch)) {
      return [];
    }
    if (!preg_match_all('/<th[^>]*>([\s\S]*?)<\/th>/i', $headMatch[1], $thMatches)) {
      return [];
    }

    $roles = [];
    foreach ($thMatches[1] as $thHtml) {
      $label = trim(preg_replace('/\s+/', ' ', Teams::stripTags(Teams::decodeHtmlEntities($thHtml))) ?? '');
      if ($label !== '') {
        $roles[] = $label;
      }
    }

    if (!preg_match('/<tr[^>]*class="[^"]*row-body[^"]*"[^>]*>([\s\S]*?)<\/tr>/i', $tableHtml, $bodyMatch)) {
      return [];
    }
    if (!preg_match_all('/<td[^>]*>([\s\S]*?)<\/td>/i', $bodyMatch[1], $tdMatches)) {
      return [];
    }

    $players = [];
    foreach ($tdMatches[1] as $index => $tdHtml) {
      $roleLabel = $roles[$index] ?? null;
      $player = self::parseFeaturedCell($tdHtml, $roleLabel);
      if ($player !== null) {
        $players[] = $player;
      }
    }

    return $players;
  }

  /**
   * @return array{
   *   id: string,
   *   name: string,
   *   roleLabel: string|null,
   *   position: null,
   *   photoUrl: string|null,
   *   photoPath: null,
   *   statsLabel: string|null,
   *   sourceUrl: string|null
   * }|null
   */
  private static function parseFeaturedCell(string $tdHtml, ?string $roleLabel): ?array
  {
    if (!preg_match('/href="([^"]+)"/i', $tdHtml, $hrefMatch)) {
      return null;
    }

    $sourceUrl = self::toAbsoluteUrl(html_entity_decode($hrefMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $name = null;
    if (preg_match('/class="stat-name[^"]*"[^>]*>([\s\S]*?)<\/div>/i', $tdHtml, $nameMatch)) {
      $name = trim(preg_replace('/\s+/', ' ', Teams::stripTags(Teams::decodeHtmlEntities($nameMatch[1]))) ?? '');
    }
    if (($name === null || $name === '') && preg_match('/alt="([^"]*)"/i', $tdHtml, $altMatch)) {
      $name = Teams::decodeHtmlEntities(trim($altMatch[1]));
    }
    if ($name === null || $name === '') {
      return null;
    }

    $statRaw = null;
    if (preg_match('/class="stat-num[^"]*"[^>]*>([\s\S]*?)<\/div>/i', $tdHtml, $statMatch)) {
      $statRaw = trim(preg_replace('/\s+/', ' ', Teams::stripTags(Teams::decodeHtmlEntities($statMatch[1]))) ?? '');
    }

    $photoUrl = null;
    if (preg_match('/<img[^>]+src="([^"]+)"/i', $tdHtml, $imgMatch)) {
      $photoUrl = self::toAbsoluteUrl(html_entity_decode($imgMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    return [
      'id' => self::playerIdFromUrl($sourceUrl, $name, $photoUrl),
      'name' => $name,
      'roleLabel' => $roleLabel,
      'position' => null,
      'photoUrl' => $photoUrl,
      'photoPath' => null,
      'statsLabel' => self::formatStatsLabel($roleLabel, $statRaw),
      'sourceUrl' => $sourceUrl,
    ];
  }

  /**
   * @param list<array<string, mixed>> $featuredPlayers
   * @return array{name: string, goals: int}|null
   */
  public static function pichichiFromFeatured(array $featuredPlayers): ?array
  {
    foreach ($featuredPlayers as $player) {
      $role = (string) ($player['roleLabel'] ?? '');
      if (!preg_match('/goleador/i', $role)) {
        continue;
      }
      $name = trim((string) ($player['name'] ?? ''));
      if ($name === '') {
        continue;
      }
      $goals = null;
      $stats = (string) ($player['statsLabel'] ?? '');
      if (preg_match('/(\d+)/', $stats, $m)) {
        $goals = (int) $m[1];
      }
      if ($goals === null || $goals < 0) {
        continue;
      }
      return [
        'name' => $name,
        'goals' => $goals,
      ];
    }
    return null;
  }

  /**
   * Fallback: top non-goalkeeper scorer from Rendimiento table.
   *
   * @return array{name: string, goals: int}|null
   */
  public static function parsePichichiFromSquadTable(string $html): ?array
  {
    $best = null;
    $section = null;

    if (!preg_match_all('/<tr[^>]*>([\s\S]*?)<\/tr>/i', $html, $rows)) {
      return null;
    }

    foreach ($rows[1] as $rowHtml) {
      if (preg_match('/<th[^>]*class="[^"]*main[^"]*"[^>]*>([\s\S]*?)<\/th>/i', $rowHtml, $sectionMatch)) {
        $section = trim(preg_replace('/\s+/', ' ', Teams::stripTags(Teams::decodeHtmlEntities($sectionMatch[1]))) ?? '');
        continue;
      }

      if ($section !== null && preg_match('/portero/i', $section)) {
        continue;
      }

      $jobTitle = null;
      if (preg_match('/"jobTitle"\s*:\s*"([^"]*)"/i', $rowHtml, $jobMatch)) {
        $jobTitle = Teams::decodeHtmlEntities($jobMatch[1]);
      }
      if ($jobTitle !== null && preg_match('/portero/i', $jobTitle)) {
        continue;
      }

      $name = null;
      if (preg_match('/<td[^>]*class="name"[^>]*>[\s\S]*?<a[^>]*>([\s\S]*?)<\/a>/i', $rowHtml, $nameMatch)) {
        $name = trim(preg_replace('/\s+/', ' ', Teams::stripTags(Teams::decodeHtmlEntities($nameMatch[1]))) ?? '');
      } elseif (preg_match('/"name"\s*:\s*"([^"]+)"/i', $rowHtml, $jsonName)) {
        $name = Teams::decodeHtmlEntities(trim($jsonName[1]));
      }
      if ($name === null || $name === '') {
        continue;
      }

      if (!preg_match_all(
        '/<td[^>]*data-content-tab="team_performance"[^>]*>([\s\S]*?)<\/td>/i',
        $rowHtml,
        $perfMatches,
      )) {
        continue;
      }
      if (count($perfMatches[1]) < 3) {
        continue;
      }

      $goalsText = trim(preg_replace('/\s+/', ' ', Teams::stripTags($perfMatches[1][2])) ?? '');
      if (!preg_match('/^(\d+)$/', $goalsText, $goalsMatch)) {
        continue;
      }
      $goals = (int) $goalsMatch[1];
      if ($goals <= 0) {
        continue;
      }

      if ($best === null || $goals > $best['goals']) {
        $best = [
          'name' => $name,
          'goals' => $goals,
        ];
      }
    }

    return $best;
  }

  private static function formatStatsLabel(?string $roleLabel, ?string $statRaw): ?string
  {
    if ($statRaw === null || $statRaw === '') {
      return null;
    }
    $role = $roleLabel ?? '';
    if (preg_match('/goleador/i', $role) && preg_match('/(\d+)/', $statRaw, $m)) {
      return $m[1] . ' Goles';
    }
    if (preg_match('/asistente/i', $role) && preg_match('/(\d+)/', $statRaw, $m)) {
      return $m[1] . ' Asistencias';
    }
    if (preg_match('/sancionado/i', $role) && preg_match('/(\d+)/', $statRaw, $m)) {
      return $m[1] . ' Tarjetas';
    }
    if (preg_match('/minutos/i', $role)) {
      return str_ends_with($statRaw, "'") ? $statRaw : ($statRaw . "'");
    }
    return $statRaw;
  }

  private static function playerIdFromUrl(string $url, string $name, ?string $photoUrl = null): string
  {
    foreach ([$url, $photoUrl ?? ''] as $candidate) {
      if ($candidate !== '' && preg_match('/(\d{4,})(?:\?|$|\/)/', $candidate, $m)) {
        return 'player-besoccer-' . $m[1];
      }
    }
    return 'player-besoccer-' . substr(sha1(strtolower($name)), 0, 12);
  }

  private static function toAbsoluteUrl(string $value): string
  {
    $value = trim($value);
    if ($value === '') {
      return $value;
    }
    if (str_starts_with($value, '//')) {
      return 'https:' . $value;
    }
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
    return '.jpg';
  }

  /**
   * @return array{localPath: string, contentHash: string, publicUrl: string, changed: bool}
   */
  private static function downloadAssetIfChanged(
    string $sourceUrl,
    string $targetDir,
    string $fileBase,
  ): array {
    $buffer = HttpClient::fetchBuffer($sourceUrl);
    $hash = Teams::contentHash($buffer);
    $ext = self::extensionFromUrl($sourceUrl);
    $fileName = $fileBase . $ext;
    $localPath = $targetDir . '/' . $fileName;
    $publicUrl = Config::publicBaseUrl() . '/assets/players/' . $fileName;

    if (is_file($localPath)) {
      $existing = file_get_contents($localPath);
      if (is_string($existing) && Teams::contentHash($existing) === $hash) {
        return [
          'localPath' => $localPath,
          'contentHash' => $hash,
          'publicUrl' => $publicUrl,
          'changed' => false,
        ];
      }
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
}
