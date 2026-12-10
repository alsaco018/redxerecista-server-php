<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Scrapers;

use RedXerecista\Sports\Config;
use RedXerecista\Sports\Utils\Teams;

final class Rfaf
{
  /**
   * RFAF obfuscates score digits via packed `ntype(id, n, i, fakeClass)`.
   * Real digit = LOOKUP[(i * 10) + n].
   *
   * @var list<int>
   */
  private const NTYPE_LOOKUP = [
    2, 5, 9, 4, 1, 0, 8, 6, 3, 7, 1, 3, 5, 7, 9, 0, 2, 4, 6, 8, 0, 2, 4, 6, 8, 1, 3,
    5, 7, 9, 7, 5, 2, 0, 9, 6, 3, 8, 4, 1,
  ];

  /** @var list<string> */
  private const DAY_LABELS = ['Dom', 'Lun', 'Mar', 'Mié', 'Jue', 'Vie', 'Sáb'];

  /** @var list<string> */
  private const DAY_PILL = ['DOMINGO', 'LUNES', 'MARTES', 'MIÉRCOLES', 'JUEVES', 'VIERNES', 'SÁBADO'];

  private static function parseScoreSide(string $html): ?int
  {
    if (preg_match('/ntype\("([^"]+)",(\d+),(\d+),"([^"]+)"\)/', $html, $ntype)) {
      $n = (int) $ntype[2];
      $i = (int) $ntype[3];
      $index = $i * 10 + $n;
      if (isset(self::NTYPE_LOOKUP[$index])) {
        return self::NTYPE_LOOKUP[$index];
      }
      return null;
    }

    if (preg_match('/content:"(?:\\\\00([0-9a-fA-F]{2})|(\d+))"/', $html, $css)) {
      if (!empty($css[1])) {
        return (int) chr(hexdec($css[1]));
      }
      return (int) $css[2];
    }

    if (preg_match('/<i class=fa-solid>(\d+)<\/i>/', $html, $plain)) {
      return (int) $plain[1];
    }

    return null;
  }

  private static function parseDdMmYyyy(string $value): ?\DateTimeImmutable
  {
    if (!preg_match('/^(\d{1,2})-(\d{1,2})-(\d{4})$/', trim($value), $match)) {
      return null;
    }
    $day = (int) $match[1];
    $month = (int) $match[2];
    $year = (int) $match[3];
    try {
      return new \DateTimeImmutable(sprintf('%04d-%02d-%02dT12:00:00+00:00', $year, $month, $day));
    } catch (\Exception) {
      return null;
    }
  }

  /**
   * @return array{kickoffAt: ?string, kickoffLabel: ?string}
   */
  private static function parseKickoff(?string $clockText, string $jornadaDateLabel): array
  {
    if ($clockText === null) {
      return ['kickoffAt' => null, 'kickoffLabel' => null];
    }

    $cleaned = trim(preg_replace('/\s+/', ' ', Teams::decodeHtmlEntities($clockText)) ?? '');
    if (preg_match('/(\d{1,2})-(\d{1,2})-(\d{4})\s*-\s*(\d{1,2}):(\d{2})/', $cleaned, $full)) {
      $iso = sprintf(
        '%s-%02d-%02dT%02d:%s:00',
        $full[3],
        (int) $full[2],
        (int) $full[1],
        (int) $full[4],
        $full[5],
      );
      return [
        'kickoffAt' => $iso,
        'kickoffLabel' => sprintf('%02d:%s', (int) $full[4], $full[5]),
      ];
    }

    if (preg_match('/(\d{1,2})-(\d{1,2})-(\d{4})/', $cleaned)) {
      return ['kickoffAt' => null, 'kickoffLabel' => null];
    }

    if (preg_match('/(\d{1,2}):(\d{2})/', $cleaned, $timeOnly)) {
      $jornadaDate = self::parseDdMmYyyy($jornadaDateLabel);
      if ($jornadaDate === null) {
        return [
          'kickoffAt' => null,
          'kickoffLabel' => $timeOnly[1] . ':' . $timeOnly[2],
        ];
      }
      $yyyy = $jornadaDate->format('Y');
      $mm = $jornadaDate->format('m');
      $dd = $jornadaDate->format('d');
      $hh = sprintf('%02d', (int) $timeOnly[1]);
      $min = $timeOnly[2];
      return [
        'kickoffAt' => $yyyy . '-' . $mm . '-' . $dd . 'T' . $hh . ':' . $min . ':00',
        'kickoffLabel' => $hh . ':' . $min,
      ];
    }

    return ['kickoffAt' => null, 'kickoffLabel' => $cleaned !== '' ? $cleaned : null];
  }

  private static function classifyMatch(
    ?int $homeScore,
    ?int $awayScore,
    ?string $kickoffAt,
    string $rawRow,
  ): string {
    if (preg_match('/aplaz|suspend/i', $rawRow)) {
      return 'postponed';
    }
    if (preg_match('/anulad|cancel/i', $rawRow)) {
      return 'cancelled';
    }
    if ($homeScore !== null && $awayScore !== null) {
      return 'finished';
    }
    if (preg_match('/vivo|live|descanso/i', $rawRow)) {
      return 'live';
    }
    return 'scheduled';
  }

  /**
   * @return list<array{number: int, dateLabel: string, date: string}>
   */
  private static function parseJornadaHeaders(string $html): array
  {
    $entries = [];
    if (preg_match_all(
      '/<h5 class=card-title>Jornada\s+(\d+)\s*<span[^>]*>\(([^)]+)\)<\/h5>/i',
      $html,
      $matches,
      PREG_SET_ORDER,
    ) === false) {
      return [];
    }
    foreach ($matches as $match) {
      $number = (int) $match[1];
      $dateLabel = trim($match[2]);
      $date = self::parseDdMmYyyy($dateLabel);
      if ($number < 1 || $date === null) {
        continue;
      }
      $entries[] = [
        'number' => $number,
        'dateLabel' => str_replace('-', '/', $dateLabel),
        'date' => $date->format('Y-m-d\TH:i:s.000\Z'),
      ];
    }
    usort($entries, static fn(array $a, array $b): int => $a['number'] <=> $b['number']);
    return $entries;
  }

  private static function extractJornadaChunk(string $html, int $jornada): ?string
  {
    $header = '/<h5 class=card-title>Jornada\s+' . $jornada . '\s*<span[^>]*>\(([^)]+)\)<\/h5>/i';
    if (!preg_match($header, $html, $startMatch, PREG_OFFSET_CAPTURE)) {
      return null;
    }
    $start = (int) $startMatch[0][1];
    $afterHeader = $start + strlen($startMatch[0][0]);
    $rest = substr($html, $afterHeader);
    if (preg_match('/<h5 class=card-title>Jornada\s+\d+/i', $rest, $endMatch, PREG_OFFSET_CAPTURE)) {
      $end = $afterHeader + (int) $endMatch[0][1];
    } else {
      $end = strlen($html);
    }
    return substr($html, $start, $end - $start);
  }

  /**
   * @return list<array<string, mixed>>
   */
  private static function parseMatchesInJornada(string $chunk, int $jornada, string $dateLabelRaw): array
  {
    $rows = preg_split('/<div class=row style="border-top:/i', $chunk) ?: [];
    array_shift($rows);
    $matches = [];

    foreach ($rows as $row) {
      if (preg_match_all('/<span class=font_responsive>\s*([^<]+?)\s*<\/span>/i', $row, $teamMatches) === false) {
        continue;
      }
      $teams = [];
      foreach ($teamMatches[1] as $team) {
        $teams[] = Teams::decodeHtmlEntities(trim($team));
      }
      if (count($teams) < 2) {
        continue;
      }

      $homeScore = null;
      $awayScore = null;
      if (preg_match('/<td align=center>\s*([\s\S]*?)\s*<\/td>\s*<td width="45%">/i', $row, $center)) {
        $parts = preg_split('/<i class="fa fa-minus"[^>]*>\s*<\/i>/i', $center[1]) ?: [];
        if (count($parts) === 2) {
          $homeScore = self::parseScoreSide($parts[0]);
          $awayScore = self::parseScoreSide($parts[1]);
        }
      }

      $clock = null;
      if (preg_match('/fa-clock[^>]*>\s*<\/i>\s*([^<]+)/i', $row, $clockMatch)) {
        $clock = $clockMatch[1];
      }
      $venueRaw = null;
      if (preg_match('/fa-map-marker[^>]*>\s*<\/i>\s*([^<]+)/i', $row, $venueMatch)) {
        $venueRaw = $venueMatch[1];
      }

      $kickoff = self::parseKickoff($clock, str_replace('/', '-', $dateLabelRaw));
      $status = self::classifyMatch($homeScore, $awayScore, $kickoff['kickoffAt'], $row);
      $homeName = $teams[0];
      $awayName = $teams[1];
      $id = 'rfaf-' . $jornada . '-' . Teams::stableTeamId($homeName) . '-' . Teams::stableTeamId($awayName);

      $matches[] = [
        'id' => $id,
        'jornada' => $jornada,
        'homeName' => $homeName,
        'awayName' => $awayName,
        'homeScore' => $homeScore,
        'awayScore' => $awayScore,
        'status' => $status,
        'kickoffAt' => $kickoff['kickoffAt'],
        'kickoffLabel' => $kickoff['kickoffLabel'],
        'venueRaw' => $venueRaw !== null
          ? trim(preg_replace('/\s+/', ' ', Teams::decodeHtmlEntities($venueRaw)) ?? '')
          : null,
        'venueLabel' => $venueRaw !== null ? Teams::shortenVenue($venueRaw) : null,
      ];
    }

    return $matches;
  }

  /**
   * @return list<array<string, mixed>>
   */
  private static function parseDetailedStandings(string $html): array
  {
    $rows = [];
    $pattern = '/<td[^>]*>\s*(\d+)\s*<\/td>\s*<td[^>]*>\s*<a[^>]*>\s*([^<]+?)\s*<\/a>[\s\S]*?<\/tr>/i';

    $formByTeam = [];
    $simpleChunkStart = strrpos($html, 'Ordenar por');
    $simpleChunk = $simpleChunkStart !== false ? substr($html, $simpleChunkStart) : '';
    if (preg_match_all($pattern, $simpleChunk, $simpleMatches, PREG_SET_ORDER) !== false) {
      foreach ($simpleMatches as $match) {
        $name = Teams::decodeHtmlEntities(trim($match[2]));
        $form = Teams::formFromTitles($match[0]);
        if ($name !== '' && $form !== []) {
          $formByTeam[Teams::normalizeTeamKey($name)] = $form;
        }
      }
    }

    $golesHeader = strpos($html, '>Goles<');
    $chunk = $golesHeader !== false
      ? substr($html, max(0, $golesHeader - 500), 120500)
      : $html;

    if (preg_match_all($pattern, $chunk, $detailMatches, PREG_SET_ORDER) !== false) {
      foreach ($detailMatches as $match) {
        $position = (int) $match[1];
        $name = Teams::decodeHtmlEntities(trim($match[2]));
        if ($position < 1 || $name === '') {
          continue;
        }
        $rowHtml = $match[0];
        if (preg_match_all('/>(\d+)</', $rowHtml, $numMatches) === false) {
          continue;
        }
        $nums = array_map('intval', $numMatches[1]);
        if (count($nums) < 11) {
          continue;
        }
        [
          $points,
          $homePlayed,
          $homeWon,
          $homeDrawn,
          $homeLost,
          $awayPlayed,
          $awayWon,
          $awayDrawn,
          $awayLost,
          $goalsFor,
          $goalsAgainst,
        ] = $nums;

        $key = Teams::normalizeTeamKey($name);
        $rows[] = [
          'id' => Teams::stableTeamId($name),
          'position' => $position,
          'name' => $name,
          'displayName' => Teams::displayTeamName($name),
          'crestUrl' => null,
          'points' => $points,
          'played' => $homePlayed + $awayPlayed,
          'won' => $homeWon + $awayWon,
          'drawn' => $homeDrawn + $awayDrawn,
          'lost' => $homeLost + $awayLost,
          'goalsFor' => $goalsFor,
          'goalsAgainst' => $goalsAgainst,
          'goalDiff' => $goalsFor - $goalsAgainst,
          'form' => $formByTeam[$key] ?? Teams::formFromTitles($rowHtml),
        ];
      }
    }

    if ($rows !== []) {
      usort($rows, static fn(array $a, array $b): int => $a['position'] <=> $b['position']);
      return $rows;
    }

    if (preg_match_all($pattern, $simpleChunk, $fallbackMatches, PREG_SET_ORDER) !== false) {
      foreach ($fallbackMatches as $match) {
        $position = (int) $match[1];
        $name = Teams::decodeHtmlEntities(trim($match[2]));
        $rowHtml = $match[0];
        if (preg_match_all('/>(\d+)</', $rowHtml, $numMatches) === false) {
          continue;
        }
        $nums = array_map('intval', $numMatches[1]);
        if (count($nums) < 5) {
          continue;
        }
        [$points, $played, $won, $drawn, $lost] = $nums;
        $key = Teams::normalizeTeamKey($name);
        $rows[] = [
          'id' => Teams::stableTeamId($name),
          'position' => $position,
          'name' => $name,
          'displayName' => Teams::displayTeamName($name),
          'crestUrl' => null,
          'points' => $points,
          'played' => $played,
          'won' => $won,
          'drawn' => $drawn,
          'lost' => $lost,
          'goalsFor' => 0,
          'goalsAgainst' => 0,
          'goalDiff' => 0,
          'form' => $formByTeam[$key] ?? Teams::formFromTitles($rowHtml),
        ];
      }
    }

    usort($rows, static fn(array $a, array $b): int => $a['position'] <=> $b['position']);
    return $rows;
  }

  private static function startOfMadridDay(\DateTimeImmutable $value): int
  {
    $tz = new \DateTimeZone(Config::timezone());
    $local = $value->setTimezone($tz);
    return (int) (new \DateTimeImmutable(
      $local->format('Y-m-d') . 'T00:00:00',
      new \DateTimeZone('UTC'),
    ))->format('U');
  }

  /**
   * @param list<array{number: int, dateLabel: string, date: string}> $jornadas
   * @param array<int, list<array<string, mixed>>> $matchesByJornada
   */
  private static function resolveActiveJornada(array $jornadas, array $matchesByJornada, ?\DateTimeImmutable $now = null): int
  {
    if ($jornadas === []) {
      return 1;
    }
    $now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    $today = self::startOfMadridDay($now);

    foreach ($jornadas as $meta) {
      $jornadaDay = self::startOfMadridDay(new \DateTimeImmutable($meta['date']));
      $matches = $matchesByJornada[$meta['number']] ?? [];
      $xerez = null;
      foreach ($matches as $match) {
        if (Config::isXerezName((string) $match['homeName']) || Config::isXerezName((string) $match['awayName'])) {
          $xerez = $match;
          break;
        }
      }

      if ($jornadaDay > $today) {
        return $meta['number'];
      }
      if ($jornadaDay === $today) {
        return $meta['number'];
      }
      if ($xerez !== null) {
        if (($xerez['status'] ?? '') !== 'finished') {
          return $meta['number'];
        }
        continue;
      }
      foreach ($matches as $match) {
        if (($match['status'] ?? '') !== 'finished') {
          return $meta['number'];
        }
      }
    }

    return $jornadas[count($jornadas) - 1]['number'] ?? 1;
  }

  public static function formatKickoffDisplay(?string $kickoffLabel, ?string $kickoffAt): ?string
  {
    if ($kickoffAt !== null && $kickoffLabel !== null) {
      [$datePart] = explode('T', $kickoffAt, 2);
      [$y, $m, $d] = array_map('intval', explode('-', $datePart));
      $utcDate = new \DateTimeImmutable(sprintf('%04d-%02d-%02dT12:00:00+00:00', $y, $m, $d));
      $day = self::DAY_LABELS[(int) $utcDate->format('w')] ?? '';
      return $day . ' ' . $kickoffLabel;
    }
    return $kickoffLabel;
  }

  public static function formatKickoffPill(?string $kickoffLabel, ?string $kickoffAt): ?string
  {
    if ($kickoffLabel === null) {
      return null;
    }
    if ($kickoffAt !== null) {
      [$datePart] = explode('T', $kickoffAt, 2);
      [$y, $m, $d] = array_map('intval', explode('-', $datePart));
      $utcDate = new \DateTimeImmutable(sprintf('%04d-%02d-%02dT12:00:00+00:00', $y, $m, $d));
      $day = self::DAY_PILL[(int) $utcDate->format('w')] ?? '';
      return $day . ' ' . $kickoffLabel . 'H';
    }
    return $kickoffLabel . 'H';
  }

  public static function statusLabelFor(string $status, ?string $kickoffDisplay): string
  {
    return match ($status) {
      'live' => 'EN VIVO · MINUTO A MINUTO',
      'finished' => 'RESULTADO FINAL',
      'postponed' => 'PARTIDO APLAZADO',
      'cancelled' => 'PARTIDO ANULADO',
      default => $kickoffDisplay !== null ? 'PRÓXIMO · ' . $kickoffDisplay : 'PRÓXIMO PARTIDO',
    };
  }

  /**
   * @param array<string, mixed> $raw
   * @param array<string, array<string, mixed>> $standings
   * @param array<string, string|null> $crestByTeamId
   * @return array<string, mixed>
   */
  public static function toFixtureMatch(
    array $raw,
    array $standings,
    array $crestByTeamId,
    ?string $featuredId,
  ): array {
    $homeId = Teams::stableTeamId((string) $raw['homeName']);
    $awayId = Teams::stableTeamId((string) $raw['awayName']);
    $homeStanding = $standings[$homeId] ?? $standings[Teams::normalizeTeamKey((string) $raw['homeName'])] ?? null;
    $awayStanding = $standings[$awayId] ?? $standings[Teams::normalizeTeamKey((string) $raw['awayName'])] ?? null;

    $scoreLabel = ($raw['homeScore'] !== null && $raw['awayScore'] !== null)
      ? $raw['homeScore'] . ' - ' . $raw['awayScore']
      : null;
    $kickoffDisplay = self::formatKickoffDisplay(
      isset($raw['kickoffLabel']) ? (string) $raw['kickoffLabel'] : null,
      isset($raw['kickoffAt']) ? (string) $raw['kickoffAt'] : null,
    );
    $middle = $scoreLabel ?? ($raw['kickoffLabel'] ?? '-');

    $buildSide = static function (string $name, string $id, ?array $standing) use ($crestByTeamId): array {
      $points = isset($standing['points']) ? (int) $standing['points'] : null;
      return [
        'id' => $id,
        'name' => $name,
        'displayName' => Teams::displayTeamName($name),
        'position' => isset($standing['position']) ? (int) $standing['position'] : null,
        'positionLabel' => Teams::positionLabelFor(isset($standing['position']) ? (int) $standing['position'] : null),
        'crestUrl' => Teams::resolveCrestUrl($name, $crestByTeamId)
          ?? ($crestByTeamId[$id] ?? null)
          ?? ($standing['crestUrl'] ?? null),
        'points' => $points,
        'pointsLabel' => $points === null ? '— pts' : $points . ' pts',
        'form' => isset($standing['form']) && is_array($standing['form']) ? $standing['form'] : [],
      ];
    };

    $isXerezFixture = Config::isXerezName((string) $raw['homeName']) || Config::isXerezName((string) $raw['awayName']);

    return [
      'id' => $raw['id'],
      'path' => $raw['id'],
      'matchUrl' => Config::rfafCalendarUrl((int) $raw['jornada']),
      'home' => $buildSide((string) $raw['homeName'], $homeId, is_array($homeStanding) ? $homeStanding : null),
      'away' => $buildSide((string) $raw['awayName'], $awayId, is_array($awayStanding) ? $awayStanding : null),
      'middle' => $middle,
      'status' => $raw['status'],
      'kickoffLabel' => $raw['kickoffLabel'] ?? null,
      'kickoffDisplay' => $kickoffDisplay,
      'kickoffPillLabel' => self::formatKickoffPill(
        isset($raw['kickoffLabel']) ? (string) $raw['kickoffLabel'] : null,
        isset($raw['kickoffAt']) ? (string) $raw['kickoffAt'] : null,
      ),
      'scoreLabel' => $scoreLabel,
      'homeScore' => $raw['homeScore'],
      'awayScore' => $raw['awayScore'],
      'venueLabel' => $isXerezFixture ? ($raw['venueLabel'] ?? null) : null,
      'kickoffAt' => $raw['kickoffAt'] ?? null,
      'isFeatured' => $featuredId !== null && $raw['id'] === $featuredId,
    ];
  }

  /**
   * Merge NFG_CmpJornada scores into raw calendar matches (active jornada only).
   *
   * @param list<array<string, mixed>> $rawMatches
   * @param list<array{homeName: string, awayName: string, homeScore: ?int, awayScore: ?int, status: string}> $cmpMatches
   * @return list<array<string, mixed>>
   */
  public static function mergeCmpScoresIntoRawMatches(array $rawMatches, array $cmpMatches): array
  {
    if ($cmpMatches === []) {
      return $rawMatches;
    }

    $byPair = [];
    foreach ($cmpMatches as $cmp) {
      $key = Teams::normalizeTeamKey($cmp['homeName']) . '|' . Teams::normalizeTeamKey($cmp['awayName']);
      $byPair[$key] = $cmp;
    }

    foreach ($rawMatches as &$raw) {
      $key = Teams::normalizeTeamKey((string) $raw['homeName'])
        . '|'
        . Teams::normalizeTeamKey((string) $raw['awayName']);
      $cmp = $byPair[$key] ?? null;
      if ($cmp === null) {
        continue;
      }
      if ($cmp['homeScore'] !== null && $cmp['awayScore'] !== null) {
        $raw['homeScore'] = $cmp['homeScore'];
        $raw['awayScore'] = $cmp['awayScore'];
        $raw['status'] = $cmp['status'] !== 'scheduled' ? $cmp['status'] : 'finished';
      } elseif (in_array($cmp['status'], ['live', 'postponed', 'cancelled'], true)) {
        $raw['status'] = $cmp['status'];
      }
    }
    unset($raw);

    return $rawMatches;
  }

  /**
   * Official results board (NFG_CmpJornada) — current/active jornada only.
   *
   * @return list<array{homeName: string, awayName: string, homeScore: ?int, awayScore: ?int, status: string}>
   */
  public static function parseCmpJornadaMatches(string $html): array
  {
    $matches = [];
    if (preg_match_all(
      '/class=font_widgetL>[\s\S]*?<a[^>]*>\s*([^<]+?)\s*<\/a>[\s\S]*?class=font_widgetV>[\s\S]*?<a[^>]*>\s*([^<]+?)\s*<\/a>/i',
      $html,
      $blocks,
      PREG_SET_ORDER,
    ) === false) {
      return [];
    }

    foreach ($blocks as $block) {
      $homeName = Teams::decodeHtmlEntities(trim($block[1]));
      $awayName = Teams::decodeHtmlEntities(trim($block[2]));
      if ($homeName === '' || $awayName === '') {
        continue;
      }

      $homeScore = null;
      $awayScore = null;
      $statusHint = 'scheduled';
      if (preg_match_all('/class="(wid2_resultado_[^"]*)"[^>]*>([\s\S]*?)<\/span>/i', $block[0], $sides, PREG_SET_ORDER)) {
        $scores = [];
        foreach ($sides as $side) {
          $className = strtolower($side[1]);
          if (str_contains($className, 'enjuego')) {
            $statusHint = 'live';
          } elseif (str_contains($className, 'cerrada') || str_contains($className, 'prov')) {
            $statusHint = 'finished';
          }
          $scores[] = self::parseScoreSide($side[2]);
        }
        if (count($scores) >= 2) {
          $homeScore = $scores[0];
          $awayScore = $scores[1];
        }
      }

      if (preg_match('/aplaz|suspend/i', $block[0])) {
        $statusHint = 'postponed';
      } elseif (preg_match('/anulad|cancel/i', $block[0])) {
        $statusHint = 'cancelled';
      }

      if ($homeScore !== null && $awayScore !== null && $statusHint === 'scheduled') {
        $statusHint = 'finished';
      }

      $matches[] = [
        'homeName' => $homeName,
        'awayName' => $awayName,
        'homeScore' => $homeScore,
        'awayScore' => $awayScore,
        'status' => $statusHint,
      ];
    }

    return $matches;
  }

  /**
   * Apply CmpJornada scores onto a cached match-center payload (fixtures + featured).
   *
   * @param array<string, mixed> $center
   * @param list<array{homeName: string, awayName: string, homeScore: ?int, awayScore: ?int, status: string}> $cmpMatches
   * @return array{center: array<string, mixed>, xerezFinished: bool}
   */
  public static function applyCmpScoresToCenter(array $center, array $cmpMatches): array
  {
    $byPair = [];
    foreach ($cmpMatches as $cmp) {
      $key = Teams::normalizeTeamKey($cmp['homeName']) . '|' . Teams::normalizeTeamKey($cmp['awayName']);
      $byPair[$key] = $cmp;
    }

    $fixtures = is_array($center['fixtures'] ?? null) ? $center['fixtures'] : [];
    $xerezFinished = false;

    foreach ($fixtures as &$fixture) {
      $homeName = (string) ($fixture['home']['name'] ?? '');
      $awayName = (string) ($fixture['away']['name'] ?? '');
      $key = Teams::normalizeTeamKey($homeName) . '|' . Teams::normalizeTeamKey($awayName);
      $cmp = $byPair[$key] ?? null;
      if ($cmp === null) {
        continue;
      }

      if ($cmp['homeScore'] !== null && $cmp['awayScore'] !== null) {
        $fixture['homeScore'] = $cmp['homeScore'];
        $fixture['awayScore'] = $cmp['awayScore'];
        $fixture['scoreLabel'] = $cmp['homeScore'] . ' - ' . $cmp['awayScore'];
        $fixture['middle'] = $fixture['scoreLabel'];
        $fixture['status'] = $cmp['status'] !== 'scheduled' ? $cmp['status'] : 'finished';
      } elseif (in_array($cmp['status'], ['live', 'postponed', 'cancelled'], true)) {
        $fixture['status'] = $cmp['status'];
      }

      if (
        (Config::isXerezName($homeName) || Config::isXerezName($awayName))
        && ($fixture['status'] ?? '') === 'finished'
        && !empty($fixture['scoreLabel'])
      ) {
        $xerezFinished = true;
      }
    }
    unset($fixture);

    $center['fixtures'] = $fixtures;
    $featured = is_array($center['featured'] ?? null) ? $center['featured'] : null;
    if ($featured !== null) {
      $featuredId = (string) ($featured['id'] ?? '');
      foreach ($fixtures as $fixture) {
        if ((string) ($fixture['id'] ?? '') !== $featuredId) {
          continue;
        }
        $featured['scoreLabel'] = $fixture['scoreLabel'] ?? null;
        $featured['status'] = $fixture['status'] ?? $featured['status'];
        $featured['statusLabel'] = self::statusLabelFor(
          (string) ($fixture['status'] ?? 'scheduled'),
          isset($fixture['kickoffDisplay']) ? (string) $fixture['kickoffDisplay'] : null,
        );
        $center['featured'] = $featured;
        break;
      }
    }

    return [
      'center' => $center,
      'xerezFinished' => $xerezFinished,
    ];
  }

  /**
   * Load one matchday from VisCalendario_Vis?CodJornada=N.
   * Past jornada finals are only reliable on that jornada's calendar page.
   *
   * @param array{number: int, dateLabel: string, date: string} $meta
   * @return list<array<string, mixed>>
   */
  private static function fetchCalendarMatchesForJornada(array $meta): array
  {
    $html = HttpClient::fetchRfafHtml(Config::rfafCalendarUrl($meta['number']));
    $chunk = self::extractJornadaChunk($html, $meta['number']);
    if ($chunk === null) {
      return [];
    }
    $dateLabelRaw = str_replace('/', '-', $meta['dateLabel']);
    return self::parseMatchesInJornada($chunk, $meta['number'], $dateLabelRaw);
  }

  /**
   * @param array{number: int, dateLabel: string, date: string} $meta
   * @return list<array<string, mixed>>
   */
  private static function fetchCalendarMatchesForJornadaResilient(array $meta): array
  {
    $lastError = null;
    for ($attempt = 1; $attempt <= 2; $attempt += 1) {
      try {
        if ($attempt > 1) {
          HttpClient::resetRfafSession();
          usleep(700_000);
        }
        return self::fetchCalendarMatchesForJornada($meta);
      } catch (\Throwable $error) {
        $lastError = $error;
        error_log(sprintf(
          '[rfaf] calendar fetch failed jornada=%d attempt=%d: %s',
          $meta['number'],
          $attempt,
          $error->getMessage(),
        ));
      }
    }
    throw $lastError instanceof \Throwable
      ? $lastError
      : new \RuntimeException('calendar fetch failed jornada=' . $meta['number']);
  }

  /**
   * @param list<array{number: int, dateLabel: string, date: string}> $jornadas
   * @return array<int, list<array<string, mixed>>>
   */
  private static function parseAllJornadasFromHtml(string $html, array $jornadas): array
  {
    $matchesByJornada = [];
    foreach ($jornadas as $meta) {
      $chunk = self::extractJornadaChunk($html, $meta['number']);
      if ($chunk === null) {
        $matchesByJornada[$meta['number']] = [];
        continue;
      }
      $dateLabelRaw = str_replace('/', '-', $meta['dateLabel']);
      $matchesByJornada[$meta['number']] = self::parseMatchesInJornada(
        $chunk,
        $meta['number'],
        $dateLabelRaw,
      );
    }
    return $matchesByJornada;
  }

  /**
   * RFAF data rules:
   * - Past jornadas → NFG_VisCalendario_Vis (CodJornada = that matchday)
   * - Active jornada results → NFG_CmpJornada (CodJornada = active)
   * Future schedule can stay on the bootstrap calendar page (no finals yet).
   *
   * @return array{
   *   jornadas: list<array{number: int, dateLabel: string, date: string}>,
   *   matchesByJornada: array<int, list<array<string, mixed>>>,
   *   standings: list<array<string, mixed>>,
   *   activeJornada: int
   * }
   */
  public static function scrape(): array
  {
    // Bootstrap from the active-ish calendar tip (J1 headers still list every matchday).
    $bootstrapHtml = HttpClient::fetchRfafHtml(Config::rfafCalendarUrl(1));
    $jornadas = self::parseJornadaHeaders($bootstrapHtml);
    if ($jornadas === []) {
      throw new \RuntimeException('RFAF calendar did not contain jornada headers');
    }

    $bootstrapMatches = self::parseAllJornadasFromHtml($bootstrapHtml, $jornadas);
    $provisionalActive = self::resolveActiveJornada($jornadas, $bootstrapMatches);

    $matchesByJornada = $bootstrapMatches;
    foreach ($jornadas as $meta) {
      // Past + active finals must be read from that jornada's own calendar page.
      if ($meta['number'] > $provisionalActive) {
        continue;
      }
      usleep(350_000);
      try {
        $matchesByJornada[$meta['number']] = self::fetchCalendarMatchesForJornadaResilient($meta);
      } catch (\Throwable $error) {
        error_log(sprintf(
          '[rfaf] keeping bootstrap calendar rows for jornada=%d (%s)',
          $meta['number'],
          $error->getMessage(),
        ));
      }
    }

    $activeJornada = self::resolveActiveJornada($jornadas, $matchesByJornada);

    // Current matchday scores come from CmpJornada (news MatchCard + partidos hero).
    usleep(350_000);
    try {
      $cmpHtml = HttpClient::fetchRfafHtml(Config::rfafCmpJornadaUrl($activeJornada));
      $cmpMatches = self::parseCmpJornadaMatches($cmpHtml);
      if ($cmpMatches !== []) {
        $matchesByJornada[$activeJornada] = self::mergeCmpScoresIntoRawMatches(
          $matchesByJornada[$activeJornada] ?? [],
          $cmpMatches,
        );
      }
    } catch (\Throwable $error) {
      error_log('[rfaf] CmpJornada fetch failed for active=' . $activeJornada . ': ' . $error->getMessage());
      HttpClient::resetRfafSession();
    }

    $activeJornada = self::resolveActiveJornada($jornadas, $matchesByJornada);

    usleep(350_000);
    try {
      $standingsHtml = HttpClient::fetchRfafHtml(Config::rfafStandingsUrl($activeJornada));
    } catch (\Throwable) {
      HttpClient::resetRfafSession();
      usleep(500_000);
      $standingsHtml = HttpClient::fetchRfafHtml(Config::rfafStandingsUrl($jornadas[0]['number']));
    }

    $standings = self::parseDetailedStandings($standingsHtml);
    if ($standings === []) {
      throw new \RuntimeException('RFAF standings table could not be parsed');
    }

    usleep(350_000);
    $pichichi = self::scrapeXerezPichichi($activeJornada);

    return [
      'jornadas' => $jornadas,
      'matchesByJornada' => $matchesByJornada,
      'standings' => $standings,
      'activeJornada' => $activeJornada,
      'pichichi' => $pichichi,
    ];
  }

  /**
   * "SAAVEDRA PEREIRA, JOAQUIN" → "Joaquin Saavedra"
   */
  private static function formatRfafPlayerName(string $raw): string
  {
    $cleaned = trim(preg_replace('/\s+/', ' ', $raw) ?? '');
    if ($cleaned === '') {
      return $cleaned;
    }

    $title = static function (string $value): string {
      $parts = preg_split('/\s+/', mb_strtolower($value)) ?: [];
      $out = [];
      foreach ($parts as $part) {
        if ($part === '') {
          continue;
        }
        $out[] = mb_strtoupper(mb_substr($part, 0, 1)) . mb_substr($part, 1);
      }
      return implode(' ', $out);
    };

    $comma = mb_strpos($cleaned, ',');
    if ($comma === false) {
      return $title($cleaned);
    }

    $surnames = trim(mb_substr($cleaned, 0, $comma));
    $givenParts = preg_split('/\s+/', trim(mb_substr($cleaned, $comma + 1))) ?: [];
    $given = $givenParts[0] ?? '';
    $surnameParts = preg_split('/\s+/', $surnames) ?: [];
    $mainSurname = $surnameParts[0] ?? $surnames;

    return trim($title($given) . ' ' . $title($mainSurname));
  }

  /**
   * Top Xerez Deportivo FC scorer from NFG_CMP_Goleadores HTML.
   *
   * @return array{name: string, goals: int}|null
   */
  public static function parseXerezPichichi(string $html): ?array
  {
    $best = null;

    if (!preg_match_all('/<tr[^>]*>([\s\S]*?)<\/tr>/i', $html, $rows)) {
      return null;
    }

    foreach ($rows[1] as $rowHtml) {
      if (!preg_match_all('/<td[^>]*>([\s\S]*?)<\/td>/i', $rowHtml, $cellMatches)) {
        continue;
      }
      $cells = [];
      foreach ($cellMatches[1] as $cellHtml) {
        $cells[] = trim(preg_replace('/\s+/', ' ', Teams::stripTags(Teams::decodeHtmlEntities($cellHtml))) ?? '');
      }
      if (count($cells) < 5) {
        continue;
      }

      $playerRaw = $cells[0] ?? '';
      $teamRaw = $cells[1] ?? '';
      if ($playerRaw === '' || !Config::isXerezName($teamRaw)) {
        continue;
      }

      $goals = null;
      if (preg_match('/<strong>\s*(\d+)\s*<\/strong>/i', $rowHtml, $strong)) {
        $goals = (int) $strong[1];
      } elseif (preg_match('/(\d+)/', $cells[4] ?? '', $plain)) {
        $goals = (int) $plain[1];
      }
      if ($goals === null || $goals < 0) {
        continue;
      }

      if ($best === null || $goals > $best['goals']) {
        $best = [
          'name' => self::formatRfafPlayerName($playerRaw),
          'goals' => $goals,
        ];
      }
    }

    return $best;
  }

  /**
   * @return array{name: string, goals: int}|null
   */
  public static function scrapeXerezPichichi(int $jornada): ?array
  {
    try {
      $html = HttpClient::fetchRfafHtml(Config::rfafGoleadoresUrl($jornada));
      return self::parseXerezPichichi($html);
    } catch (\Throwable $error) {
      error_log('[rfaf] Goleadores fetch failed for jornada=' . $jornada . ': ' . $error->getMessage());
      return null;
    }
  }

  /**
   * @param list<array<string, mixed>> $standings
   * @return array<string, array<string, mixed>>
   */
  public static function standingsMapByName(array $standings): array
  {
    $map = [];
    foreach ($standings as $row) {
      $map[Teams::normalizeTeamKey((string) $row['name'])] = $row;
      $map[(string) $row['id']] = $row;
    }
    return $map;
  }
}
