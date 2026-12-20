<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Services;

use RedXerecista\Sports\Cache\BadgeCatalog;
use RedXerecista\Sports\Cache\CacheStore;
use RedXerecista\Sports\Cache\ScrapeLock;
use RedXerecista\Sports\Config;
use RedXerecista\Sports\Scrapers\BeSoccer;
use RedXerecista\Sports\Scrapers\LaPreferente;
use RedXerecista\Sports\Scrapers\Rfaf;
use RedXerecista\Sports\Utils\Teams;

final class Pipeline
{
  /**
   * Keep only in-progress live scores when the fresh scrape still has blanks.
   * Finished scores must come from VisCalendario_Vis (past) / CmpJornada (active)
   * so a wrong cached final can never freeze forever.
   *
   * @param list<array<string, mixed>> $rawMatches
   * @param array<string, mixed>|null $previousCenter
   * @return list<array<string, mixed>>
   */
  private static function preserveKnownScores(array $rawMatches, ?array $previousCenter): array
  {
    if ($previousCenter === null || !isset($previousCenter['fixtures']) || !is_array($previousCenter['fixtures'])) {
      return $rawMatches;
    }

    $previousById = [];
    foreach ($previousCenter['fixtures'] as $fixture) {
      if (!is_array($fixture) || !isset($fixture['id'])) {
        continue;
      }
      $previousById[(string) $fixture['id']] = $fixture;
    }

    foreach ($rawMatches as &$raw) {
      if ($raw['homeScore'] !== null && $raw['awayScore'] !== null) {
        continue;
      }
      $previous = $previousById[(string) ($raw['id'] ?? '')] ?? null;
      if ($previous === null) {
        continue;
      }
      $prevStatus = (string) ($previous['status'] ?? '');
      $prevHome = $previous['homeScore'] ?? null;
      $prevAway = $previous['awayScore'] ?? null;
      if (
        $prevStatus === 'live'
        && $prevHome !== null
        && $prevAway !== null
      ) {
        $raw['homeScore'] = $prevHome;
        $raw['awayScore'] = $prevAway;
        $raw['status'] = 'live';
      } elseif (in_array($prevStatus, ['postponed', 'cancelled'], true)) {
        $raw['status'] = $prevStatus;
      }
    }
    unset($raw);

    return $rawMatches;
  }

  /**
   * @param array<string, mixed> $featured
   */
  private static function buildBadgeLabel(array $featured): ?string
  {
    $positions = array_values(array_filter(
      [$featured['home']['position'] ?? null, $featured['away']['position'] ?? null],
      static fn($value): bool => is_int($value),
    ));
    if (in_array(1, $positions, true) && array_filter($positions, static fn(int $p): bool => $p <= 3)) {
      return 'DUELO CUMBRE';
    }
    if (count($positions) === 2 && max($positions) <= 4) {
      return 'ALTA TABLA';
    }
    return null;
  }

  /**
   * @param array<string, mixed> $previousCenters
   * @return array{
   *   featuredPlayers: list<array<string, mixed>>,
   *   pichichi: array{name: string, goals: int}|null
   * }
   */
  private static function previousHighlights(array $previousCenters): array
  {
    foreach ($previousCenters as $center) {
      if (!is_array($center)) {
        continue;
      }
      $stats = is_array($center['teamStats'] ?? null) ? $center['teamStats'] : [];
      $players = is_array($stats['featuredPlayers'] ?? null) ? $stats['featuredPlayers'] : [];
      if ($players === []) {
        continue;
      }
      $pichichi = null;
      $name = trim((string) ($stats['pichichiName'] ?? ''));
      if ($name !== '' && isset($stats['pichichiGoals']) && is_numeric($stats['pichichiGoals'])) {
        $pichichi = [
          'name' => $name,
          'goals' => (int) $stats['pichichiGoals'],
        ];
      }
      return [
        'featuredPlayers' => array_values($players),
        'pichichi' => $pichichi,
      ];
    }

    return [
      'featuredPlayers' => [],
      'pichichi' => null,
    ];
  }

  /**
   * @param array<string, mixed> $center
   */
  private static function validateCenter(array $center): bool
  {
    if (empty($center['featured']['home']['name']) || empty($center['featured']['away']['name'])) {
      return false;
    }
    if (!isset($center['fixtures']) || !is_array($center['fixtures']) || $center['fixtures'] === []) {
      return false;
    }
    if (!isset($center['standings']) || !is_array($center['standings']) || count($center['standings']) < 2) {
      return false;
    }
    return true;
  }

  /**
   * @return array<string, mixed>
   */
  public static function run(string $reason): array
  {
    if (!ScrapeLock::acquire()) {
      throw new \RuntimeException('A scrape is already running');
    }

    $attemptedAt = gmdate('Y-m-d\TH:i:s.000\Z');
    CacheStore::resetMemory();
    $previous = CacheStore::getSnapshot();

    CacheStore::updateMetadata([
      'status' => 'running',
      'lastAttemptedAt' => $attemptedAt,
      'lastError' => null,
    ]);

    try {
      $rfaf = Rfaf::scrape();
      $existingBadges = BadgeCatalog::resolve(
        is_array($previous['badges'] ?? null) ? $previous['badges'] : [],
      );
      $previousCenters = is_array($previous['centersByJornada'] ?? null) ? $previous['centersByJornada'] : [];

      // VisCalendario often lags behind CmpJornada live scores — keep finished results.
      foreach ($rfaf['matchesByJornada'] as $jornadaNumber => $matches) {
        $previousCenter = $previousCenters[(string) $jornadaNumber] ?? null;
        $rfaf['matchesByJornada'][$jornadaNumber] = self::preserveKnownScores(
          $matches,
          is_array($previousCenter) ? $previousCenter : null,
        );
      }

      $lpf = LaPreferente::scrapeExtras($existingBadges);
      $crestByTeamId = LaPreferente::crestMapFromBadges($lpf['badges']);
      $beSoccer = BeSoccer::scrapeSquadExtras();
      $freshFeaturedPlayers = is_array($beSoccer['featuredPlayers'] ?? null)
        ? $beSoccer['featuredPlayers']
        : [];
      $beSoccerOk = $freshFeaturedPlayers !== [];
      if (!$beSoccerOk) {
        $kept = self::previousHighlights($previousCenters);
        if ($kept['featuredPlayers'] !== []) {
          $beSoccer['featuredPlayers'] = $kept['featuredPlayers'];
        }
        if (($beSoccer['pichichi'] ?? null) === null && $kept['pichichi'] !== null) {
          $beSoccer['pichichi'] = $kept['pichichi'];
        }
      }

      $allMatches = [];
      $allXerezMatches = [];
      foreach ($rfaf['matchesByJornada'] as $matches) {
        foreach ($matches as $match) {
          $allMatches[] = $match;
          if (Config::isXerezName((string) $match['homeName']) || Config::isXerezName((string) $match['awayName'])) {
            $allXerezMatches[] = $match;
          }
        }
      }
      $streaks = Streaks::computeXerezStreaks($allXerezMatches);
      // Form from finished RFAF results (not La Preferente, not HTML title scraping).
      $formByTeam = Streaks::computeFormByTeam($allMatches);

      $standings = [];
      foreach ($rfaf['standings'] as $row) {
        $row['crestUrl'] = Teams::resolveCrestUrl((string) $row['name'], $crestByTeamId)
          ?? ($crestByTeamId[(string) $row['id']] ?? null)
          ?? ($row['crestUrl'] ?? null);
        $computedForm = Streaks::formForTeamName($formByTeam, (string) $row['name']);
        if ($computedForm !== []) {
          $row['form'] = $computedForm;
        }
        $standings[] = $row;
      }
      $standingsMap = Rfaf::standingsMapByName($standings);
      $xerezStanding = null;
      foreach ($standings as $row) {
        if (Config::isXerezName((string) $row['name'])) {
          $xerezStanding = $row;
          break;
        }
      }

      $centersByJornada = [];
      $competition = Config::competition();

      foreach ($rfaf['jornadas'] as $meta) {
        $rawMatches = $rfaf['matchesByJornada'][$meta['number']] ?? [];
        if ($rawMatches === []) {
          continue;
        }

        $featuredRaw = null;
        foreach ($rawMatches as $match) {
          if (Config::isXerezName((string) $match['homeName']) || Config::isXerezName((string) $match['awayName'])) {
            $featuredRaw = $match;
            break;
          }
        }
        $featuredRaw ??= $rawMatches[0];

        $fixtures = [];
        foreach ($rawMatches as $raw) {
          $fixtures[] = Rfaf::toFixtureMatch($raw, $standingsMap, $crestByTeamId, (string) $featuredRaw['id']);
        }

        $featuredFixture = null;
        foreach ($fixtures as $fixture) {
          if (!empty($fixture['isFeatured'])) {
            $featuredFixture = $fixture;
            break;
          }
        }
        $featuredFixture ??= $fixtures[0];

        $venueFullLabel = $featuredRaw['venueRaw'] ?? null;
        $venueLabel = $featuredRaw['venueLabel']
          ?? (Config::isXerezName((string) $featuredRaw['homeName']) ? Config::xerez()['defaultHomeVenue'] : null);

        $homeForm = Streaks::formForTeamName($formByTeam, (string) $featuredFixture['home']['name']);
        $awayForm = Streaks::formForTeamName($formByTeam, (string) $featuredFixture['away']['name']);
        if ($homeForm !== []) {
          $featuredFixture['home']['form'] = $homeForm;
        }
        if ($awayForm !== []) {
          $featuredFixture['away']['form'] = $awayForm;
        }

        $featured = [
          'id' => $featuredFixture['id'],
          'jornada' => $meta['number'],
          'jornadaDate' => $meta['dateLabel'],
          'competitionLabel' => $competition['label'],
          'home' => $featuredFixture['home'],
          'away' => $featuredFixture['away'],
          'kickoffLabel' => $featuredFixture['kickoffLabel'],
          'kickoffDisplay' => $featuredFixture['kickoffDisplay'],
          'kickoffPillLabel' => $featuredFixture['kickoffPillLabel'],
          'venueLabel' => $venueLabel,
          'venueFullLabel' => $venueFullLabel,
          'scoreLabel' => $featuredFixture['scoreLabel'],
          'status' => $featuredFixture['status'],
          // Featured card links to the CmpJornada board for this matchday.
          'matchUrl' => Config::rfafCmpJornadaUrl((int) $meta['number']),
          'statusLabel' => Rfaf::statusLabelFor(
            (string) $featuredFixture['status'],
            isset($featuredFixture['kickoffDisplay']) ? (string) $featuredFixture['kickoffDisplay'] : null,
          ),
          'kickoffAt' => $featuredFixture['kickoffAt'],
          'badgeLabel' => null,
          'keyFact' => null,
        ];
        $featured['badgeLabel'] = self::buildBadgeLabel($featured);
        $featured['keyFact'] = Streaks::buildKeyFact(
          $featured,
          $streaks['winStreak'],
          $streaks['unbeatenStreak'],
          isset($xerezStanding['points']) ? (int) $xerezStanding['points'] : null,
          isset($xerezStanding['goalsFor']) ? (int) $xerezStanding['goalsFor'] : 0,
          isset($xerezStanding['goalsAgainst']) ? (int) $xerezStanding['goalsAgainst'] : 0,
        );

        $pichichi = is_array($beSoccer['pichichi'] ?? null) ? $beSoccer['pichichi'] : null;

        $center = [
          'competitionId' => $competition['competicion'],
          'competitionLabel' => $competition['label'],
          'seasonShortLabel' => $competition['seasonShortLabel'],
          'groupId' => $competition['grupo'],
          'jornadas' => $rfaf['jornadas'],
          'activeJornada' => $rfaf['activeJornada'],
          'currentJornada' => $meta['number'],
          'featured' => $featured,
          'fixtures' => $fixtures,
          'standings' => $standings,
          'teamStats' => [
            'goalsFor' => isset($xerezStanding['goalsFor']) ? (int) $xerezStanding['goalsFor'] : 0,
            'goalsAgainst' => isset($xerezStanding['goalsAgainst']) ? (int) $xerezStanding['goalsAgainst'] : 0,
            'pichichiName' => is_array($pichichi) ? ($pichichi['name'] ?? null) : null,
            'pichichiGoals' => is_array($pichichi) && isset($pichichi['goals']) && is_int($pichichi['goals'])
              ? $pichichi['goals']
              : null,
            'winStreak' => $streaks['winStreak'],
            'unbeatenStreak' => $streaks['unbeatenStreak'],
            'recentForm' => $streaks['form'],
            'formLabel' => $streaks['formLabel'],
            'seasonShortLabel' => $competition['seasonShortLabel'],
            'featuredPlayers' => $beSoccer['featuredPlayers'] ?? [],
          ],
        ];

        if (!self::validateCenter($center)) {
          continue;
        }
        $centersByJornada[(string) $meta['number']] = $center;
      }

      if ($centersByJornada === []) {
        throw new \RuntimeException('Scrape produced no valid match-center payloads');
      }

      $badges = ($lpf['structureValid'] && $lpf['badges'] !== [])
        ? $lpf['badges']
        : $existingBadges;

      $metadata = [
        'cacheVersion' => Config::cacheVersion(),
        'lastSuccessfulAt' => gmdate('Y-m-d\TH:i:s.000\Z'),
        'lastAttemptedAt' => $attemptedAt,
        'lastError' => null,
        'status' => 'success',
        'sourceAvailability' => [
          'rfaf' => true,
          'laPreferente' => $lpf['sourceAvailable'] && $lpf['structureValid'],
          'beSoccer' => $beSoccerOk,
        ],
        'competitionId' => $competition['competicion'],
        'activeJornada' => $rfaf['activeJornada'],
        'dataFreshness' => 'fresh',
      ];

      $previousJobs = is_array($previous['postMatchJobs'] ?? null) ? $previous['postMatchJobs'] : [];
      $postMatchJobs = PostMatchJobs::syncFromCenters($previousJobs, $centersByJornada, [
        'scrapedNow' => true,
        'beSoccerOk' => $beSoccerOk,
      ]);

      error_log(sprintf(
        '[pipeline] scrape ok reason=%s jornadas=%d active=%d',
        $reason,
        count($centersByJornada),
        $rfaf['activeJornada'],
      ));

      CacheStore::replaceCentersAtomic([
        'centersByJornada' => $centersByJornada,
        'badges' => $badges,
        'metadata' => $metadata,
        'postMatchJobs' => $postMatchJobs,
      ]);

      CacheStore::resetMemory();
      return CacheStore::getSnapshot();
    } catch (\Throwable $error) {
      $previousCenters = is_array($previous['centersByJornada'] ?? null) ? $previous['centersByJornada'] : [];
      $prevMeta = is_array($previous['metadata'] ?? null) ? $previous['metadata'] : CacheStore::emptyMetadata();
      CacheStore::updateMetadata([
        'status' => 'error',
        'lastAttemptedAt' => $attemptedAt,
        'lastError' => $error->getMessage(),
        'dataFreshness' => $previousCenters !== [] ? 'stale' : 'empty',
        'sourceAvailability' => [
          'rfaf' => false,
          'laPreferente' => (bool) ($prevMeta['sourceAvailability']['laPreferente'] ?? false),
          'beSoccer' => (bool) ($prevMeta['sourceAvailability']['beSoccer'] ?? false),
        ],
      ]);
      throw $error;
    } finally {
      ScrapeLock::release();
    }
  }

  public static function isScrapeRunning(): bool
  {
    return ScrapeLock::isRunning();
  }
}
