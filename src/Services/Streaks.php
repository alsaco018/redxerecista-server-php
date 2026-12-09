<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Services;

use RedXerecista\Sports\Config;
use RedXerecista\Sports\Utils\Teams;

/**
 * Streak detection for Xerez Deportivo FC only.
 *
 * Only fixtures involving Xerez Deportivo FC are considered. Rival form / other
 * clubs' results are ignored. A defeat ('L') ends both win and unbeaten streaks.
 */
final class Streaks
{
  /**
   * @param list<array<string, mixed>> $matches
   * @return array{
   *   winStreak: int,
   *   unbeatenStreak: int,
   *   form: list<'W'|'D'|'L'>,
   *   formLabel: ?string,
   *   results: list<'W'|'D'|'L'>
   * }
   */
  public static function computeXerezStreaks(array $matches): array
  {
    // Hard filter: only Xerez Deportivo FC fixtures enter the streak timeline.
    $matches = array_values(array_filter(
      $matches,
      static function (array $match): bool {
        $home = (string) ($match['homeName'] ?? '');
        $away = (string) ($match['awayName'] ?? '');
        return Config::isXerezName($home) || Config::isXerezName($away);
      },
    ));

    usort($matches, static function (array $a, array $b): int {
      $jornadaCmp = ((int) ($a['jornada'] ?? 0)) <=> ((int) ($b['jornada'] ?? 0));
      if ($jornadaCmp !== 0) {
        return $jornadaCmp;
      }
      $aTime = !empty($a['kickoffAt']) ? strtotime((string) $a['kickoffAt']) : 0;
      $bTime = !empty($b['kickoffAt']) ? strtotime((string) $b['kickoffAt']) : 0;
      return $aTime <=> $bTime;
    });

    $results = [];
    foreach ($matches as $match) {
      $result = self::resultForXerez($match);
      if ($result !== null) {
        $results[] = $result;
      }
    }

    $winStreak = 0;
    for ($index = count($results) - 1; $index >= 0; $index -= 1) {
      if ($results[$index] !== 'W') {
        break;
      }
      $winStreak += 1;
    }

    // Unbeaten streak: consecutive W/D from the latest match; any L ends it.
    $unbeatenStreak = 0;
    for ($index = count($results) - 1; $index >= 0; $index -= 1) {
      if ($results[$index] === 'L') {
        break;
      }
      $unbeatenStreak += 1;
    }

    $formLabel = null;
    if ($winStreak >= 2) {
      $formLabel = $winStreak . ' consecutive wins';
    } elseif ($winStreak === 1) {
      $formLabel = '1 consecutive win';
    } elseif ($unbeatenStreak >= 2) {
      $formLabel = $unbeatenStreak . ' matches unbeaten';
    } elseif ($unbeatenStreak === 1 && ($results[count($results) - 1] ?? null) === 'D') {
      $formLabel = '1 match unbeaten';
    }

    return [
      'winStreak' => $winStreak,
      'unbeatenStreak' => $unbeatenStreak,
      'form' => array_slice($results, -5),
      'formLabel' => $formLabel,
      'results' => $results,
    ];
  }

  /**
   * Flatten finished fixtures from every cached match-center (for form-by-team).
   *
   * @param array<string, mixed> $centers
   * @return list<array<string, mixed>>
   */
  public static function allFinishedMatchesFromCenters(array $centers): array
  {
    $matches = [];
    foreach ($centers as $key => $center) {
      if (!is_array($center)) {
        continue;
      }
      $jornada = (int) ($center['currentJornada'] ?? $key);
      $fixtures = is_array($center['fixtures'] ?? null) ? $center['fixtures'] : [];
      foreach ($fixtures as $fixture) {
        if (!is_array($fixture)) {
          continue;
        }
        $status = (string) ($fixture['status'] ?? '');
        $homeScore = $fixture['homeScore'] ?? null;
        $awayScore = $fixture['awayScore'] ?? null;
        if ($status !== 'finished' || $homeScore === null || $awayScore === null) {
          // Fallback: parse scoreLabel when status/scores are incomplete.
          $scoreLabel = isset($fixture['scoreLabel']) && is_string($fixture['scoreLabel'])
            ? $fixture['scoreLabel']
            : '';
          if ($scoreLabel === '' || preg_match('/(\d+)\s*-\s*(\d+)/', $scoreLabel, $m) !== 1) {
            continue;
          }
          $homeScore = (int) $m[1];
          $awayScore = (int) $m[2];
          $status = 'finished';
        }
        $homeName = (string) ($fixture['home']['name'] ?? '');
        $awayName = (string) ($fixture['away']['name'] ?? '');
        if ($homeName === '' || $awayName === '') {
          continue;
        }
        $matches[] = [
          'jornada' => (int) ($fixture['jornada'] ?? $jornada),
          'status' => 'finished',
          'homeName' => $homeName,
          'awayName' => $awayName,
          'homeScore' => (int) $homeScore,
          'awayScore' => (int) $awayScore,
          'kickoffAt' => isset($fixture['kickoffAt']) && is_string($fixture['kickoffAt'])
            ? $fixture['kickoffAt']
            : null,
        ];
      }
    }
    return $matches;
  }

  /**
   * Build streak input rows from cached match-center featured fixtures.
   *
   * @param array<string, mixed> $centers
   * @return list<array<string, mixed>>
   */
  public static function matchesFromCenters(array $centers): array
  {
    $matches = [];
    foreach ($centers as $key => $center) {
      if (!is_array($center)) {
        continue;
      }
      $featured = is_array($center['featured'] ?? null) ? $center['featured'] : null;
      if ($featured === null) {
        continue;
      }

      $homeName = (string) ($featured['home']['name'] ?? '');
      $awayName = (string) ($featured['away']['name'] ?? '');
      if ($homeName === '' || $awayName === '') {
        continue;
      }
      if (!Config::isXerezName($homeName) && !Config::isXerezName($awayName)) {
        continue;
      }

      $jornada = (int) ($featured['jornada'] ?? $center['currentJornada'] ?? $key);
      [$homeScore, $awayScore] = self::scoresFromFeatured($featured);

      $matches[] = [
        'jornada' => $jornada,
        'status' => (string) ($featured['status'] ?? 'scheduled'),
        'homeName' => $homeName,
        'awayName' => $awayName,
        'homeScore' => $homeScore,
        'awayScore' => $awayScore,
        'kickoffAt' => isset($featured['kickoffAt']) && is_string($featured['kickoffAt'])
          ? $featured['kickoffAt']
          : null,
      ];
    }

    return $matches;
  }

  /**
   * @param array<string, mixed> $featured
   * @return array{0: ?int, 1: ?int}
   */
  private static function scoresFromFeatured(array $featured): array
  {
    $scoreLabel = isset($featured['scoreLabel']) && is_string($featured['scoreLabel'])
      ? $featured['scoreLabel']
      : '';
    if ($scoreLabel !== '' && preg_match('/(\d+)\s*-\s*(\d+)/', $scoreLabel, $match) === 1) {
      return [(int) $match[1], (int) $match[2]];
    }

    $homeScore = $featured['homeScore'] ?? null;
    $awayScore = $featured['awayScore'] ?? null;
    return [
      is_numeric($homeScore) ? (int) $homeScore : null,
      is_numeric($awayScore) ? (int) $awayScore : null,
    ];
  }

  /**
   * Human-readable "Dato clave" line from streak counters.
   *
   * @param array<string, mixed> $featured
   */
  public static function buildKeyFact(
    array $featured,
    int $winStreak,
    int $unbeatenStreak,
    ?int $points,
    int $goalsFor,
    int $goalsAgainst,
  ): ?string {
    // Prefer the longer story: a long unbeaten run beats a shorter win streak.
    if ($unbeatenStreak >= 2 && $unbeatenStreak > $winStreak) {
      return 'Dato clave: El Xerez DFC lleva ' . $unbeatenStreak . ' partidos sin perder.';
    }
    if ($winStreak >= 2) {
      return 'Dato clave: El Xerez DFC encadena ' . $winStreak . ' victorias seguidas este curso.';
    }
    if ($unbeatenStreak >= 2) {
      return 'Dato clave: El Xerez DFC lleva ' . $unbeatenStreak . ' partidos sin perder.';
    }

    $homePos = $featured['home']['position'] ?? null;
    $awayPos = $featured['away']['position'] ?? null;
    if ($awayPos === 1 || $homePos === 1) {
      $leader = $homePos === 1 ? $featured['home'] : $featured['away'];
      return 'Dato clave: ' . $leader['displayName'] . ' lidera el grupo con ' . $leader['pointsLabel'] . '.';
    }
    if ($points !== null) {
      return 'Dato clave: El Xerez DFC suma ' . $points . ' pts (' . $goalsFor . ' GF / ' . $goalsAgainst . ' GC).';
    }
    return null;
  }

  /**
   * Recompute streaks from finished featured results and write them into every center.
   *
   * @param array<string, mixed> $centers
   * @return array{centers: array<string, mixed>, streaks: array<string, mixed>}
   */
  public static function applyToCenters(array $centers): array
  {
    $streaks = self::computeXerezStreaks(self::matchesFromCenters($centers));

    foreach ($centers as $key => $center) {
      if (!is_array($center)) {
        continue;
      }

      $featured = is_array($center['featured'] ?? null) ? $center['featured'] : null;
      $teamStats = is_array($center['teamStats'] ?? null) ? $center['teamStats'] : [];
      $standings = is_array($center['standings'] ?? null) ? $center['standings'] : [];

      $teamStats['winStreak'] = $streaks['winStreak'];
      $teamStats['unbeatenStreak'] = $streaks['unbeatenStreak'];
      $teamStats['recentForm'] = $streaks['form'];
      $teamStats['formLabel'] = $streaks['formLabel'];

      $points = null;
      $goalsFor = (int) ($teamStats['goalsFor'] ?? 0);
      $goalsAgainst = (int) ($teamStats['goalsAgainst'] ?? 0);

      $formByTeam = self::computeFormByTeam(self::allFinishedMatchesFromCenters($centers));

      foreach ($standings as $index => $row) {
        if (!is_array($row)) {
          continue;
        }
        $name = (string) ($row['name'] ?? '');
        $computedForm = self::formForTeamName($formByTeam, $name);
        if ($computedForm !== []) {
          $standings[$index]['form'] = $computedForm;
        }
        if (!Config::isXerezName($name)) {
          continue;
        }
        $points = isset($row['points']) ? (int) $row['points'] : $points;
        $goalsFor = isset($row['goalsFor']) ? (int) $row['goalsFor'] : $goalsFor;
        $goalsAgainst = isset($row['goalsAgainst']) ? (int) $row['goalsAgainst'] : $goalsAgainst;
      }

      if (is_array($featured)) {
        $homeName = (string) ($featured['home']['name'] ?? '');
        $awayName = (string) ($featured['away']['name'] ?? '');
        $homeForm = self::formForTeamName($formByTeam, $homeName);
        $awayForm = self::formForTeamName($formByTeam, $awayName);
        if ($homeForm !== []) {
          $featured['home']['form'] = $homeForm;
        }
        if ($awayForm !== []) {
          $featured['away']['form'] = $awayForm;
        }
        $featured['keyFact'] = self::buildKeyFact(
          $featured,
          $streaks['winStreak'],
          $streaks['unbeatenStreak'],
          $points,
          $goalsFor,
          $goalsAgainst,
        );
        $center['featured'] = $featured;
      }

      $center['teamStats'] = $teamStats;
      $center['standings'] = $standings;
      $centers[$key] = $center;
    }

    return [
      'centers' => $centers,
      'streaks' => $streaks,
    ];
  }

  /**
   * Result of a fixture from Xerez Deportivo FC's perspective only (W/D/L).
   *
   * @param array<string, mixed> $match
   * @return 'W'|'D'|'L'|null
   */
  public static function resultForXerez(array $match): ?string
  {
    $home = (string) ($match['homeName'] ?? '');
    $away = (string) ($match['awayName'] ?? '');
    if (Config::isXerezName($home)) {
      return self::resultForTeam($match, $home);
    }
    if (Config::isXerezName($away)) {
      return self::resultForTeam($match, $away);
    }
    return null;
  }

  /**
   * Result of a finished fixture from one club's perspective (W/D/L).
   *
   * @param array<string, mixed> $match
   * @return 'W'|'D'|'L'|null
   */
  public static function resultForTeam(array $match, string $teamName): ?string
  {
    if (($match['status'] ?? '') !== 'finished') {
      return null;
    }
    if ($match['homeScore'] === null || $match['awayScore'] === null) {
      return null;
    }

    $home = (string) ($match['homeName'] ?? '');
    $away = (string) ($match['awayName'] ?? '');
    $teamKey = Teams::normalizeTeamKey($teamName);
    $isHome = Teams::normalizeTeamKey($home) === $teamKey
      || (Config::isXerezName($teamName) && Config::isXerezName($home));
    $isAway = Teams::normalizeTeamKey($away) === $teamKey
      || (Config::isXerezName($teamName) && Config::isXerezName($away));
    if (!$isHome && !$isAway) {
      return null;
    }

    $teamScore = $isHome ? (int) $match['homeScore'] : (int) $match['awayScore'];
    $rivalScore = $isHome ? (int) $match['awayScore'] : (int) $match['homeScore'];
    if ($teamScore > $rivalScore) {
      return 'W';
    }
    if ($teamScore < $rivalScore) {
      return 'L';
    }
    return 'D';
  }

  /**
   * Last up-to-5 results per team from finished RFAF fixtures (chronological).
   * Prefer this over fragile HTML title scraping (Ganado/Empatado/Perdido).
   *
   * @param list<array<string, mixed>> $matches
   * @return array<string, list<'W'|'D'|'L'>> keyed by stableTeamId + normalizeTeamKey
   */
  public static function computeFormByTeam(array $matches): array
  {
    $sorted = $matches;
    usort($sorted, static function (array $a, array $b): int {
      $jornadaCmp = ((int) ($a['jornada'] ?? 0)) <=> ((int) ($b['jornada'] ?? 0));
      if ($jornadaCmp !== 0) {
        return $jornadaCmp;
      }
      $aTime = !empty($a['kickoffAt']) ? strtotime((string) $a['kickoffAt']) : 0;
      $bTime = !empty($b['kickoffAt']) ? strtotime((string) $b['kickoffAt']) : 0;
      return $aTime <=> $bTime;
    });

    /** @var array<string, list<'W'|'D'|'L'>> $byId */
    $byId = [];
    /** @var array<string, string> $aliasToId */
    $aliasToId = [];

    foreach ($sorted as $match) {
      foreach (['homeName', 'awayName'] as $side) {
        $name = (string) ($match[$side] ?? '');
        if ($name === '') {
          continue;
        }
        $id = Teams::stableTeamId($name);
        $key = Teams::normalizeTeamKey($name);
        $aliasToId[$key] = $id;
        $aliasToId[$id] = $id;

        $result = self::resultForTeam($match, $name);
        if ($result === null) {
          continue;
        }
        if (!isset($byId[$id])) {
          $byId[$id] = [];
        }
        $byId[$id][] = $result;
      }
    }

    $out = [];
    foreach ($byId as $id => $results) {
      $form = array_slice($results, -5);
      $out[$id] = $form;
    }
    foreach ($aliasToId as $alias => $id) {
      if (isset($out[$id])) {
        $out[$alias] = $out[$id];
      }
    }

    return $out;
  }

  /**
   * Resolve form for a club name from computeFormByTeam() map.
   *
   * @param array<string, list<'W'|'D'|'L'>> $formByTeam
   * @return list<'W'|'D'|'L'>
   */
  public static function formForTeamName(array $formByTeam, string $teamName): array
  {
    $id = Teams::stableTeamId($teamName);
    if (isset($formByTeam[$id]) && is_array($formByTeam[$id])) {
      return array_values($formByTeam[$id]);
    }
    $key = Teams::normalizeTeamKey($teamName);
    if (isset($formByTeam[$key]) && is_array($formByTeam[$key])) {
      return array_values($formByTeam[$key]);
    }
    return [];
  }
}
