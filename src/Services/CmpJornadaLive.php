<?php

declare(strict_types=1);

namespace RedXerecista\Sports\Services;

use RedXerecista\Sports\Cache\CacheStore;
use RedXerecista\Sports\Cache\ScrapeLock;
use RedXerecista\Sports\Config;
use RedXerecista\Sports\Scrapers\HttpClient;
use RedXerecista\Sports\Scrapers\Rfaf;

/**
 * Live overlay from NFG_CmpJornada for the ACTIVE jornada only.
 * Past matchday finals come from VisCalendario_Vis during the full scrape.
 * - only on the jornada calendar day (Europe/Madrid)
 * - hourly from Xerez kickoff until match-end window
 * - never again once that jornada is marked completed
 */
final class CmpJornadaLive
{
  private const MIN_INTERVAL_SECONDS = 3600;

  /** @return array{completedJornadas: list<int>, lastFetchAt: ?string, lastFetchJornada: ?int} */
  public static function emptyTracking(): array
  {
    return [
      'completedJornadas' => [],
      'lastFetchAt' => null,
      'lastFetchJornada' => null,
    ];
  }

  /**
   * @param array<string, mixed>|null $raw
   * @return array{completedJornadas: list<int>, lastFetchAt: ?string, lastFetchJornada: ?int}
   */
  public static function normalizeTracking(?array $raw): array
  {
    $base = self::emptyTracking();
    if ($raw === null) {
      return $base;
    }
    $completed = [];
    foreach ($raw['completedJornadas'] ?? [] as $value) {
      if (is_numeric($value)) {
        $completed[] = (int) $value;
      }
    }
    $base['completedJornadas'] = array_values(array_unique($completed));
    $base['lastFetchAt'] = isset($raw['lastFetchAt']) && is_string($raw['lastFetchAt'])
      ? $raw['lastFetchAt']
      : null;
    $base['lastFetchJornada'] = isset($raw['lastFetchJornada']) && is_numeric($raw['lastFetchJornada'])
      ? (int) $raw['lastFetchJornada']
      : null;
    return $base;
  }

  /**
   * @return array{ran: bool, reason: string, jornada: ?int}
   */
  public static function processIfDue(): array
  {
    CacheStore::resetMemory();
    $snapshot = CacheStore::getSnapshot();
    $tracking = self::normalizeTracking(
      isset($snapshot['cmpJornada']) && is_array($snapshot['cmpJornada'])
        ? $snapshot['cmpJornada']
        : null,
    );

    $active = $snapshot['metadata']['activeJornada'] ?? null;
    if (!is_numeric($active)) {
      return ['ran' => false, 'reason' => 'no_active_jornada', 'jornada' => null];
    }
    $jornada = (int) $active;

    $centers = is_array($snapshot['centersByJornada'] ?? null) ? $snapshot['centersByJornada'] : [];
    $center = $centers[(string) $jornada] ?? null;
    if (!is_array($center)) {
      return ['ran' => false, 'reason' => 'center_missing', 'jornada' => $jornada];
    }

    $featured = is_array($center['featured'] ?? null) ? $center['featured'] : null;
    if ($featured === null) {
      return ['ran' => false, 'reason' => 'featured_missing', 'jornada' => $jornada];
    }

    $hasFinalScore = ($featured['status'] ?? '') === 'finished' && !empty($featured['scoreLabel']);
    $alreadyCompleted = in_array($jornada, $tracking['completedJornadas'], true);

    // Drop incomplete seals (completed flag without a stored final score).
    if ($alreadyCompleted && !$hasFinalScore) {
      $tracking['completedJornadas'] = array_values(array_filter(
        $tracking['completedJornadas'],
        static fn(int $value): bool => $value !== $jornada,
      ));
      $snapshot['cmpJornada'] = $tracking;
      CacheStore::saveSnapshot($snapshot);
      $alreadyCompleted = false;
    }

    // Sealed only when we still hold a final score.
    if ($alreadyCompleted && $hasFinalScore) {
      return ['ran' => false, 'reason' => 'jornada_completed', 'jornada' => $jornada];
    }

    // If calendar/cache already has the final Xerez score, seal and stop forever.
    if ($hasFinalScore) {
      $streaked = Streaks::applyToCenters($centers);
      $snapshot['centersByJornada'] = $streaked['centers'];
      self::markCompleted($snapshot, $tracking, $jornada);
      return ['ran' => false, 'reason' => 'already_finished_sealed', 'jornada' => $jornada];
    }

    $kickoffAt = isset($featured['kickoffAt']) ? (string) $featured['kickoffAt'] : '';
    if ($kickoffAt === '') {
      return ['ran' => false, 'reason' => 'no_kickoff', 'jornada' => $jornada];
    }

    $tz = new \DateTimeZone(Config::timezone());
    $nowMadrid = new \DateTimeImmutable('now', $tz);
    $kickoffUtc = PostMatchJobs::madridWallTimeToUtc($kickoffAt);
    $kickoffMadrid = $kickoffUtc->setTimezone($tz);

    // Only the calendar day of the Xerez kickoff.
    if ($nowMadrid->format('Y-m-d') !== $kickoffMadrid->format('Y-m-d')) {
      return ['ran' => false, 'reason' => 'not_jornada_day', 'jornada' => $jornada];
    }

    $nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    if ($nowUtc < $kickoffUtc) {
      return ['ran' => false, 'reason' => 'before_kickoff', 'jornada' => $jornada];
    }

    // Keep polling hourly until midnight Madrid (or until a final score seals the jornada).
    $endOfDayMadrid = $kickoffMadrid->setTime(23, 59, 59);
    if ($nowMadrid > $endOfDayMadrid) {
      return ['ran' => false, 'reason' => 'after_jornada_day', 'jornada' => $jornada];
    }

    if ($tracking['lastFetchAt'] !== null && $tracking['lastFetchJornada'] === $jornada) {
      try {
        $last = new \DateTimeImmutable($tracking['lastFetchAt']);
        if ($nowUtc->getTimestamp() - $last->getTimestamp() < self::MIN_INTERVAL_SECONDS) {
          return ['ran' => false, 'reason' => 'hourly_throttle', 'jornada' => $jornada];
        }
      } catch (\Exception) {
        // Ignore parse errors and allow fetch.
      }
    }

    if (ScrapeLock::isRunning()) {
      return ['ran' => false, 'reason' => 'scrape_lock', 'jornada' => $jornada];
    }

    if (!ScrapeLock::acquire()) {
      return ['ran' => false, 'reason' => 'scrape_lock', 'jornada' => $jornada];
    }

    try {
      $html = HttpClient::fetchRfafHtml(Config::rfafCmpJornadaUrl($jornada));
      $cmpMatches = Rfaf::parseCmpJornadaMatches($html);
      if ($cmpMatches === []) {
        $tracking['lastFetchAt'] = gmdate('Y-m-d\TH:i:s.000\Z');
        $tracking['lastFetchJornada'] = $jornada;
        $snapshot['cmpJornada'] = $tracking;
        CacheStore::saveSnapshot($snapshot);
        return ['ran' => true, 'reason' => 'fetched_empty', 'jornada' => $jornada];
      }

      $applied = Rfaf::applyCmpScoresToCenter($center, $cmpMatches);
      $centers[(string) $jornada] = $applied['center'];
      // Recompute W/D/L streaks + keyFact from all finished featured results.
      $streaked = Streaks::applyToCenters($centers);
      $centers = $streaked['centers'];
      $snapshot['centersByJornada'] = $centers;

      $tracking['lastFetchAt'] = gmdate('Y-m-d\TH:i:s.000\Z');
      $tracking['lastFetchJornada'] = $jornada;

      if ($applied['xerezFinished']) {
        $tracking['completedJornadas'][] = $jornada;
        $tracking['completedJornadas'] = array_values(array_unique($tracking['completedJornadas']));
        $snapshot['cmpJornada'] = $tracking;
        $snapshot['postMatchJobs'] = PostMatchJobs::syncFromCenters(
          is_array($snapshot['postMatchJobs'] ?? null) ? $snapshot['postMatchJobs'] : [],
          $centers,
        );
        CacheStore::saveSnapshot($snapshot);
        error_log('[cmp-jornada] jornada ' . $jornada . ' finished via live overlay');
        return ['ran' => true, 'reason' => 'finished_and_sealed', 'jornada' => $jornada];
      }

      $snapshot['cmpJornada'] = $tracking;
      CacheStore::saveSnapshot($snapshot);
      error_log('[cmp-jornada] overlay ok jornada=' . $jornada);
      return ['ran' => true, 'reason' => 'overlay_ok', 'jornada' => $jornada];
    } finally {
      ScrapeLock::release();
    }
  }

  /**
   * @param array<string, mixed> $snapshot
   * @param array{completedJornadas: list<int>, lastFetchAt: ?string, lastFetchJornada: ?int} $tracking
   */
  private static function markCompleted(array $snapshot, array $tracking, int $jornada): void
  {
    if (!in_array($jornada, $tracking['completedJornadas'], true)) {
      $tracking['completedJornadas'][] = $jornada;
      $tracking['completedJornadas'] = array_values(array_unique($tracking['completedJornadas']));
    }
    $snapshot['cmpJornada'] = $tracking;
    CacheStore::saveSnapshot($snapshot);
  }
}
